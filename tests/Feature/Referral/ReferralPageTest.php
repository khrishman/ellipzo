<?php

use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Services\TransactionHistoryLabels;

beforeEach(function () {
    config([
        'campaigns.platform_fee_percent' => '10',
        'referrals.enabled' => true,
        'referrals.commission_percent' => '5',
        'referrals.commission_days' => 365,
    ]);
});

test('guests are sent to log in', function () {
    $this->get('/referrals')->assertRedirect(route('login', absolute: false));
});

test('the page shows the user’s invite link, the terms and an empty list', function () {
    $user = $this->eligibleUser();

    $this->actingAs($user)->get('/referrals')->assertOk()->assertInertia(fn ($page) => $page
        ->component('referrals/index')
        ->where('enabled', true)
        ->where('code', $user->fresh()->referral_code)
        ->where('link', route('referrals.visit', ['code' => $user->fresh()->referral_code]))
        ->where('commissionPercent', '5')
        ->where('commissionDays', 365)
        ->where('totals.joined', 0)
        ->where('totals.earned.formatted', '0.00')
        ->has('referrals', 0));
});

test('the page lists friends with a short name and what each earned the user', function () {
    $referrer = $this->eligibleUser();
    $friend = $this->eligibleUser();
    $friend->forceFill(['name' => 'Sita Kumari Sharma'])->save();
    $quiet = $this->eligibleUser();
    $this->refer($referrer, $friend);
    $this->refer($referrer, $quiet);

    $advertiser = $this->fundedAdvertiser();
    $this->earnAndMature($friend, $this->activeCampaign($advertiser, '1.00', 5), $advertiser);

    $this->actingAs($referrer)->get('/referrals')->assertOk()->assertInertia(fn ($page) => $page
        ->component('referrals/index')
        ->where('totals.joined', 2)
        ->where('totals.earning', 1)
        ->where('totals.earned.formatted', '0.05')
        ->has('referrals', 2)
        ->where('referrals', fn ($items) => collect($items)->contains(fn ($item) => $item['name'] === 'Sita S.'
            && $item['earned']['formatted'] === '0.05'
            && $item['status'] === 'earning'
            && $item['commissionPercent'] === '5')));
});

test('a user never sees other people’s referrals', function () {
    $referrer = $this->eligibleUser();
    $this->refer($referrer, $this->eligibleUser());

    $this->actingAs($this->eligibleUser())->get('/referrals')->assertInertia(fn ($page) => $page
        ->where('totals.joined', 0)
        ->has('referrals', 0));
});

test('ended and disqualified referrals say so', function () {
    $referrer = $this->eligibleUser();
    $this->refer($referrer, $this->eligibleUser())->forceFill(['commission_ends_at' => now()->subDay()])->save();
    $this->refer($referrer, $this->eligibleUser())->forceFill(['disqualified_at' => now(), 'disqualified_reason' => 'shared_payout_account'])->save();

    $this->actingAs($referrer)->get('/referrals')->assertInertia(fn ($page) => $page
        ->where('referrals', fn ($items) => collect($items)->pluck('statusLabel')->sort()->values()->all() === ['Ended', 'Shares a payout account with you']));
});

test('with referrals turned off the page has no link', function () {
    config(['referrals.enabled' => false]);

    $this->actingAs($this->eligibleUser())->get('/referrals')->assertInertia(fn ($page) => $page
        ->where('enabled', false)
        ->where('link', null));
});

test('referral earnings have their own label in the transaction history', function () {
    expect(TransactionHistoryLabels::transactionTypeLabel(LedgerTransactionType::ReferralCommission))->toBe('Referral earnings');
});

test('referral earnings show up in the referrer’s transaction history', function () {
    $referrer = $this->eligibleUser();
    $friend = $this->eligibleUser();
    $this->refer($referrer, $friend);
    $advertiser = $this->fundedAdvertiser();
    $this->earnAndMature($friend, $this->activeCampaign($advertiser, '1.00', 5), $advertiser);

    $this->actingAs($referrer)->get('/transactions')->assertOk()->assertSee('Referral earnings');
});
