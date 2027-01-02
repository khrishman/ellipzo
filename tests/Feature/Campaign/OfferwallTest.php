<?php

use App\Domain\Offerwall\Enums\OfferwallConversionStatus;
use App\Domain\Offerwall\Models\OfferwallConversion;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\LedgerTransaction;
use App\Models\User;
use Illuminate\Support\Facades\Config;

const LOOTABLY_SECRET = 'lootably-test-secret';

function configureLootably(): void
{
    Config::set('offerwalls.providers.lootably.enabled', true);
    Config::set('offerwalls.providers.lootably.wall_url', 'https://wall.example.test/?placementID=abc&sid={USER_ID}');
    Config::set('offerwalls.providers.lootably.postback_secret', LOOTABLY_SECRET);
    Config::set('offerwalls.max_user_share_percent', 80);
    Config::set('offerwalls.hold_days', 14);
}

/**
 * @param  array<string, string>  $overrides
 */
function lootablyPostback(User|int $user, string $transactionId = 'conv-1', string $revenue = '1.00', string $reward = '0.70', array $overrides = []): string
{
    $params = [
        'user_id' => (string) ($user instanceof User ? $user->id : $user),
        'transaction_id' => $transactionId,
        'ip' => '203.0.113.5',
        'revenue' => $revenue,
        'reward' => $reward,
        'status' => '1',
        'offer_name' => 'Survey about phones',
        ...$overrides,
    ];

    $params['hash'] ??= hash('sha256', $params['user_id'].$params['ip'].$params['revenue'].$params['reward'].LOOTABLY_SECRET);

    return '/postbacks/offerwalls/lootably?'.http_build_query($params);
}

it('is off until the Lootably placement is set up', function () {
    $user = test()->eligibleUser();

    $this->get(lootablyPostback($user))->assertNotFound();
    $this->actingAs($user)->get('/earn/offers')->assertInertia(fn ($page) => $page->component('earn/offers')
        ->where('offerwalls', [])
        ->where('blockedReason', 'Offers and surveys are not available yet. Please check back soon.'));

    configureLootably();

    $this->actingAs($user)->get('/earn/offers')->assertInertia(fn ($page) => $page
        ->where('offerwalls.0.url', 'https://wall.example.test/?placementID=abc&sid='.$user->id)
        ->where('blockedReason', null));
});

it('credits a signed postback once, holds the reward, and gives Ellipzo the rest', function () {
    configureLootably();
    $user = test()->eligibleUser();

    $this->get(lootablyPostback($user))->assertOk()->assertSeeText('1');
    $this->get(lootablyPostback($user))->assertOk()->assertSeeText('1');

    $conversion = OfferwallConversion::query()->sole();

    expect($conversion->status)->toBe(OfferwallConversionStatus::Held)
        ->and($conversion->reward_atomic)->toBe(700_000)
        ->and($conversion->fee_atomic)->toBe(300_000)
        ->and(test()->balanceOf($user, 'earning_pending'))->toBe(700_000)
        ->and(LedgerTransaction::query()->where('type', LedgerTransactionType::OfferwallCredit->value)->count())->toBe(1);

    $this->travel(15)->days();
    $this->artisan('offerwalls:mature')->assertSuccessful();

    expect($conversion->fresh()->status)->toBe(OfferwallConversionStatus::Available)
        ->and(test()->balanceOf($user, 'earning_pending'))->toBe(0)
        ->and(test()->balanceOf($user, 'earning_available'))->toBe(700_000);
});

it('refuses a postback with a wrong hash', function () {
    configureLootably();
    $user = test()->eligibleUser();

    $this->get(lootablyPostback($user, overrides: ['hash' => str_repeat('a', 64)]))->assertForbidden();
    $this->get(lootablyPostback($user, reward: '0.90', overrides: ['hash' => hash('sha256', $user->id.'203.0.113.5'.'1.00'.'0.70'.LOOTABLY_SECRET)]))->assertForbidden();

    expect(OfferwallConversion::query()->count())->toBe(0);
});

it('caps the reward at the configured share and refuses oversized rewards', function () {
    configureLootably();
    $user = test()->eligibleUser();

    $this->get(lootablyPostback($user, 'conv-cap', '1.00', '0.95'))->assertOk();
    $this->get(lootablyPostback($user, 'conv-huge', '100.00', '60.00'))->assertOk();

    expect(OfferwallConversion::query()->where('transaction_id', 'conv-cap')->sole()->reward_atomic)->toBe(800_000)
        ->and(OfferwallConversion::query()->where('transaction_id', 'conv-huge')->sole()->status)->toBe(OfferwallConversionStatus::Rejected)
        ->and(test()->balanceOf($user, 'earning_pending'))->toBe(800_000);
});

it('records but does not credit postbacks for unknown or blocked accounts', function () {
    configureLootably();
    $blocked = test()->eligibleUser('US');
    test()->openCountry('US', earning: false);

    $this->get(lootablyPostback(999999, 'conv-nobody'))->assertOk();
    $this->get(lootablyPostback($blocked, 'conv-blocked'))->assertOk();

    expect(OfferwallConversion::query()->where('status', OfferwallConversionStatus::Rejected->value)->count())->toBe(2)
        ->and(test()->balanceOf($blocked, 'earning_pending'))->toBe(0);
});

it('takes back a reward the provider reverses during the hold', function () {
    configureLootably();
    $user = test()->eligibleUser();

    $this->get(lootablyPostback($user, 'conv-rev'))->assertOk();
    $this->get(lootablyPostback($user, 'conv-rev', overrides: ['status' => '0']))->assertOk();

    expect(OfferwallConversion::query()->sole()->status)->toBe(OfferwallConversionStatus::Reversed)
        ->and(test()->balanceOf($user, 'earning_pending'))->toBe(0)
        ->and(LedgerTransaction::query()->where('type', LedgerTransactionType::OfferwallReversal->value)->count())->toBe(1);
});

it('flags a reversal that arrives after the reward was released, without taking money', function () {
    configureLootably();
    $user = test()->eligibleUser();

    $this->get(lootablyPostback($user, 'conv-late'))->assertOk();
    $this->travel(15)->days();
    $this->artisan('offerwalls:mature')->assertSuccessful();
    $this->get(lootablyPostback($user, 'conv-late', overrides: ['status' => '0']))->assertOk();

    expect(OfferwallConversion::query()->sole()->status)->toBe(OfferwallConversionStatus::ReversedLate)
        ->and(test()->balanceOf($user, 'earning_available'))->toBe(700_000);
});

it('holds rewards longer for new accounts', function () {
    configureLootably();
    Config::set('offerwalls.new_account_hold_days', 30);
    $user = test()->eligibleUser(accountAgeDays: 2);

    $this->get(lootablyPostback($user))->assertOk();

    expect(OfferwallConversion::query()->sole()->matures_at->diffInDays(now(), true))->toBeGreaterThan(29);
});
