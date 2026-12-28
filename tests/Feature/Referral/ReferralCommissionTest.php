<?php

use App\Domain\Referral\Enums\ReferralDisqualifiedReason;
use App\Domain\Referral\Models\Referral;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Enums\RelatedEntityType;
use App\Domain\Wallet\Models\LedgerTransaction;
use App\Domain\Wallet\Services\LedgerBalanceReader;
use App\Domain\Wallet\Services\LedgerPostingEngine;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config([
        'campaigns.platform_fee_percent' => '10',
        'campaigns.platform_fee_mode' => 'on_top',
        'referrals.commission_percent' => '5',
        'referrals.commission_days' => 365,
    ]);
});

function referralTestFeeBalance(): int
{
    $account = (new WalletAccountProvisioner)->platformFeeAccount();

    return (new LedgerBalanceReader)->currentBalance($account)->balance->atomic();
}

test('a referrer gets 5% of the friend’s reward when it matures, paid from Ellipzo’s fee', function () {
    $referrer = $this->eligibleUser();
    $friend = $this->eligibleUser();
    $referral = $this->refer($referrer, $friend);

    $advertiser = $this->fundedAdvertiser();
    $submission = $this->earnAndMature($friend, $this->activeCampaign($advertiser, '1.00', 5), $advertiser);

    expect($submission->matured_at)->not->toBeNull()
        ->and($this->balanceOf($friend, 'earning_available'))->toBe(1_000_000)
        ->and($this->balanceOf($referrer, 'earning_available'))->toBe(50_000)
        ->and($this->balanceOf($referrer, 'earning_pending'))->toBe(0)
        ->and(referralTestFeeBalance())->toBe(100_000 - 50_000)
        ->and($referral->fresh()->commission_earned_atomic)->toBe(50_000);

    $posting = LedgerTransaction::query()->where('type', LedgerTransactionType::ReferralCommission->value)->sole();
    expect($posting->business_reference)->toBe('referral_commission:submission:'.$submission->id)
        ->and($posting->related_entity_type)->toBe(RelatedEntityType::Referral)
        ->and($posting->related_entity_id)->toBe($referral->id);
});

test('nothing is paid before the friend’s reward matures', function () {
    $referrer = $this->eligibleUser();
    $friend = $this->eligibleUser();
    $this->refer($referrer, $friend);

    $advertiser = $this->fundedAdvertiser();
    $service = $this->submissionService();
    $submission = $service->submit($friend, $this->activeCampaign($advertiser, '1.00', 5), 'proof', null);
    $service->approve($advertiser, $submission);
    $service->matureDue(now());

    expect($this->balanceOf($friend, 'earning_pending'))->toBe(1_000_000)
        ->and($this->balanceOf($referrer, 'earning_available'))->toBe(0)
        ->and(LedgerTransaction::query()->where('type', 'referral_commission')->count())->toBe(0);
});

test('a rejected task pays no commission', function () {
    $referrer = $this->eligibleUser();
    $friend = $this->eligibleUser();
    $this->refer($referrer, $friend);

    $advertiser = $this->fundedAdvertiser();
    $service = $this->submissionService();
    $submission = $service->submit($friend, $this->activeCampaign($advertiser, '1.00', 5), 'proof', null);
    $service->reject($advertiser, $submission, 'Wrong account');
    $service->matureDue(now()->addDays(30));

    expect($this->balanceOf($referrer, 'earning_available'))->toBe(0);
});

test('the commission is never more than Ellipzo’s fee on that task', function () {
    config(['campaigns.platform_fee_percent' => '2']);
    $referrer = $this->eligibleUser();
    $friend = $this->eligibleUser();
    $this->refer($referrer, $friend);

    $advertiser = $this->fundedAdvertiser();
    $this->earnAndMature($friend, $this->activeCampaign($advertiser, '1.00', 5), $advertiser);

    expect($this->balanceOf($referrer, 'earning_available'))->toBe(20_000)
        ->and(referralTestFeeBalance())->toBe(0);
});

test('tasks with no platform fee pay no commission, and the friend still gets paid', function () {
    config(['campaigns.platform_fee_percent' => '0']);
    $referrer = $this->eligibleUser();
    $friend = $this->eligibleUser();
    $this->refer($referrer, $friend);

    $advertiser = $this->fundedAdvertiser();
    $this->earnAndMature($friend, $this->activeCampaign($advertiser, '1.00', 5), $advertiser);

    expect($this->balanceOf($friend, 'earning_available'))->toBe(1_000_000)
        ->and($this->balanceOf($referrer, 'earning_available'))->toBe(0);
});

test('in from_reward mode the share is of what the friend actually receives', function () {
    config(['campaigns.platform_fee_mode' => 'from_reward']);
    $referrer = $this->eligibleUser();
    $friend = $this->eligibleUser();
    $this->refer($referrer, $friend);

    $advertiser = $this->fundedAdvertiser();
    $this->earnAndMature($friend, $this->activeCampaign($advertiser, '1.00', 5), $advertiser);

    // Friend gets 0.90, so 5% of that.
    expect($this->balanceOf($friend, 'earning_available'))->toBe(900_000)
        ->and($this->balanceOf($referrer, 'earning_available'))->toBe(45_000);
});

test('the rate a friend joined under stays fixed when the setting changes', function () {
    $referrer = $this->eligibleUser();
    $friend = $this->eligibleUser();
    $referral = $this->refer($referrer, $friend);
    config(['referrals.commission_percent' => '1']);

    $advertiser = $this->fundedAdvertiser();
    $this->earnAndMature($friend, $this->activeCampaign($advertiser, '1.00', 5), $advertiser);

    expect($referral->commission_bps)->toBe(500)
        ->and($this->balanceOf($referrer, 'earning_available'))->toBe(50_000);
});

test('no commission once the referral period has ended', function () {
    $referrer = $this->eligibleUser();
    $friend = $this->eligibleUser();
    $referral = $this->refer($referrer, $friend);
    $referral->forceFill(['commission_ends_at' => now()->subMinute()])->save();

    $advertiser = $this->fundedAdvertiser();
    $this->earnAndMature($friend, $this->activeCampaign($advertiser, '1.00', 5), $advertiser);

    expect($this->balanceOf($friend, 'earning_available'))->toBe(1_000_000)
        ->and($this->balanceOf($referrer, 'earning_available'))->toBe(0);
});

test('a task approved before the period ended still pays when it matures afterwards', function () {
    $referrer = $this->eligibleUser();
    $friend = $this->eligibleUser();
    $referral = $this->refer($referrer, $friend);
    $referral->forceFill(['commission_ends_at' => now()->addDay()])->save();

    $advertiser = $this->fundedAdvertiser();
    $this->earnAndMature($friend, $this->activeCampaign($advertiser, '1.00', 5), $advertiser);

    expect($this->balanceOf($referrer, 'earning_available'))->toBe(50_000);
});

test('a referrer earns nothing on tasks from their own campaigns', function () {
    $referrer = $this->fundedAdvertiser();
    $friend = $this->eligibleUser();
    $this->refer($referrer, $friend);

    $this->earnAndMature($friend, $this->activeCampaign($referrer, '1.00', 5), $referrer);

    expect($this->balanceOf($friend, 'earning_available'))->toBe(1_000_000)
        ->and($this->balanceOf($referrer, 'earning_available'))->toBe(0)
        ->and(referralTestFeeBalance())->toBe(100_000);
});

test('sharing a payout number with the friend disqualifies the referral for good', function () {
    $referrer = $this->eligibleUser();
    $friend = $this->eligibleUser();
    $referral = $this->refer($referrer, $friend);
    $this->addPayoutAccount($referrer, 'abc');
    $this->addPayoutAccount($friend, 'abc');

    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser, '1.00', 5);
    $this->earnAndMature($friend, $campaign, $advertiser);

    $referral->refresh();
    expect($referral->disqualified_reason)->toBe(ReferralDisqualifiedReason::SharedPayoutAccount)
        ->and($referral->disqualified_at)->not->toBeNull()
        ->and($this->balanceOf($friend, 'earning_available'))->toBe(1_000_000)
        ->and($this->balanceOf($referrer, 'earning_available'))->toBe(0);

    // Later tasks don't pay either, even after the shared number is gone from view.
    DB::table('payout_accounts')->where('user_id', $friend->id)->delete();
    $this->earnAndMature($friend, $this->activeCampaign($advertiser, '1.00', 5), $advertiser);

    expect($this->balanceOf($referrer, 'earning_available'))->toBe(0);
});

test('different payout numbers or methods don’t disqualify', function () {
    $referrer = $this->eligibleUser();
    $friend = $this->eligibleUser();
    $referral = $this->refer($referrer, $friend);
    $this->addPayoutAccount($referrer, 'abc', 'esewa');
    $this->addPayoutAccount($friend, 'abc', 'khalti');
    $this->addPayoutAccount($friend, 'def', 'esewa');

    $advertiser = $this->fundedAdvertiser();
    $this->earnAndMature($friend, $this->activeCampaign($advertiser, '1.00', 5), $advertiser);

    expect($referral->fresh()->isDisqualified())->toBeFalse()
        ->and($this->balanceOf($referrer, 'earning_available'))->toBe(50_000);
});

test('a suspended referrer gets no commission', function () {
    $referrer = $this->eligibleUser();
    $friend = $this->eligibleUser();
    $this->refer($referrer, $friend);
    DB::table('users')->where('id', $referrer->id)->update(['account_status' => 'suspended']);

    $advertiser = $this->fundedAdvertiser();
    $this->earnAndMature($friend, $this->activeCampaign($advertiser, '1.00', 5), $advertiser);

    expect($this->balanceOf($friend, 'earning_available'))->toBe(1_000_000)
        ->and($this->balanceOf($referrer, 'earning_available'))->toBe(0);
});

test('a short platform fee balance skips the commission but never holds up the friend’s reward', function () {
    $referrer = $this->eligibleUser();
    $friend = $this->eligibleUser();
    $referral = $this->refer($referrer, $friend);

    $advertiser = $this->fundedAdvertiser();
    $service = $this->submissionService();
    $submission = $service->submit($friend, $this->activeCampaign($advertiser, '1.00', 5), 'proof', null);
    $service->approve($advertiser, $submission);

    // Empty the platform fee account before the reward matures.
    $fee = (new WalletAccountProvisioner)->platformFeeAccount();
    $clearing = (new WalletAccountProvisioner)->providerClearingAccount('test-drain');
    (new LedgerPostingEngine)->post($this->postingCommand(entries: [
        $this->debitEntry($fee->id, 100_000),
        $this->creditEntry($clearing->id, 100_000),
    ]));

    expect($service->matureDue(now()->addDays(30)))->toBe(1);

    expect($submission->fresh()->matured_at)->not->toBeNull()
        ->and($this->balanceOf($friend, 'earning_available'))->toBe(1_000_000)
        ->and($this->balanceOf($referrer, 'earning_available'))->toBe(0)
        ->and($referral->fresh()->commission_earned_atomic)->toBe(0);
});

test('running maturity again never pays twice', function () {
    $referrer = $this->eligibleUser();
    $friend = $this->eligibleUser();
    $referral = $this->refer($referrer, $friend);

    $advertiser = $this->fundedAdvertiser();
    $this->earnAndMature($friend, $this->activeCampaign($advertiser, '1.00', 5), $advertiser);
    $this->submissionService()->matureDue(now()->addDays(31));

    expect($this->balanceOf($referrer, 'earning_available'))->toBe(50_000)
        ->and($referral->fresh()->commission_earned_atomic)->toBe(50_000)
        ->and(LedgerTransaction::query()->where('type', 'referral_commission')->count())->toBe(1);
});

test('commission adds up over several tasks and the running total matches the ledger', function () {
    $referrer = $this->eligibleUser();
    $friend = $this->eligibleUser();
    $referral = $this->refer($referrer, $friend);

    $advertiser = $this->fundedAdvertiser();
    $this->earnAndMature($friend, $this->activeCampaign($advertiser, '1.00', 5), $advertiser);
    $this->earnAndMature($friend, $this->activeCampaign($advertiser, '0.30', 5), $advertiser);

    expect($this->balanceOf($referrer, 'earning_available'))->toBe(50_000 + 15_000)
        ->and($referral->fresh()->commission_earned_atomic)->toBe(65_000);
});

test('workers who weren’t referred earn nobody a commission', function () {
    $friend = $this->eligibleUser();
    $advertiser = $this->fundedAdvertiser();
    $this->earnAndMature($friend, $this->activeCampaign($advertiser, '1.00', 5), $advertiser);

    expect(Referral::query()->count())->toBe(0)
        ->and(LedgerTransaction::query()->where('type', 'referral_commission')->count())->toBe(0)
        ->and(referralTestFeeBalance())->toBe(100_000);
});
