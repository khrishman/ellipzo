<?php

use App\Domain\Campaign\Enums\CampaignErrorCode;
use App\Domain\Campaign\Enums\CampaignStatus;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\LedgerTransaction;
use App\Domain\Wallet\Models\WalletAccount;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Support\Carbon;

// These tests cover the campaign mechanics with the platform fee off.
// PlatformFeeTest covers the fee itself.
beforeEach(function () {
    config(['campaigns.platform_fee_percent' => '0']);
});

function campaignError(callable $action): ?CampaignErrorCode
{
    try {
        $action();
    } catch (CampaignException $exception) {
        return $exception->reason;
    }

    return null;
}

test('an advertiser creates a draft with the budget worked out from reward and slots', function () {
    $advertiser = $this->eligibleUser();
    $this->openCountry('IN');

    $campaign = $this->campaignService()->create($advertiser, $this->campaignInput('0.25', 40, ['IN', 'NP']));

    expect($campaign->status)->toBe(CampaignStatus::Draft);
    expect($campaign->reward_atomic)->toBe(250_000);
    expect($campaign->budget_atomic)->toBe(10_000_000);
    expect($campaign->countries()->pluck('code')->sort()->values()->all())->toBe(['IN', 'NP']);
    expect(LedgerTransaction::count())->toBe(0);
});

test('a user whose country has advertising switched off cannot create a campaign', function () {
    $advertiser = $this->eligibleUser();
    $this->openCountry('NP', advertising: false);

    expect(campaignError(fn () => $this->campaignService()->create($advertiser, $this->campaignInput())))
        ->toBe(CampaignErrorCode::AdvertisingUnavailable);
});

test('reward, slots, schedule and countries are checked', function (array $args, CampaignErrorCode $code) {
    $advertiser = $this->eligibleUser();
    $this->openCountry('PK', earning: false);

    $input = $this->campaignInput(...$args);

    expect(campaignError(fn () => $this->campaignService()->create($advertiser, $input)))->toBe($code);
})->with([
    'reward too small' => [['reward' => '0.001'], CampaignErrorCode::InvalidReward],
    'reward too big' => [['reward' => '100.01'], CampaignErrorCode::InvalidReward],
    'no slots' => [['slots' => 0], CampaignErrorCode::InvalidSlots],
    'end in the past' => [['endsAt' => Carbon::parse('2020-01-01')], CampaignErrorCode::InvalidSchedule],
    'end before start' => [['startsAt' => Carbon::parse('2099-02-01'), 'endsAt' => Carbon::parse('2099-01-01')], CampaignErrorCode::InvalidSchedule],
    'country closed for earning' => [['countries' => ['PK']], CampaignErrorCode::InvalidCountry],
]);

test('only the owner can edit a campaign, and only while it is a draft', function () {
    $advertiser = $this->eligibleUser();
    $other = $this->eligibleUser();
    $service = $this->campaignService();
    $campaign = $service->create($advertiser, $this->campaignInput());

    expect(campaignError(fn () => $service->update($other, $campaign, $this->campaignInput(title: 'Hijacked'))))
        ->toBe(CampaignErrorCode::NotAllowed);

    $service->update($advertiser, $campaign, $this->campaignInput('1.00', 5, title: 'New title'));
    expect($campaign->fresh()->title)->toBe('New title');
    expect($campaign->fresh()->budget_atomic)->toBe(5_000_000);

    $service->submitForReview($advertiser, $campaign);

    expect(campaignError(fn () => $service->update($advertiser, $campaign, $this->campaignInput())))
        ->toBe(CampaignErrorCode::NotEditable);
});

test('staff approval activates the campaign and reserves the whole budget', function () {
    $advertiser = $this->fundedAdvertiser(20_000_000);
    $service = $this->campaignService();
    $campaign = $service->create($advertiser, $this->campaignInput('0.50', 10));
    $service->submitForReview($advertiser, $campaign);
    $staff = $this->moderator();

    $approved = $service->approve($staff, $campaign);

    expect($approved->status)->toBe(CampaignStatus::Active);
    expect($approved->reviewed_by)->toBe($staff->id);
    expect($this->balanceOf($advertiser, 'advertising_available'))->toBe(15_000_000);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(5_000_000);

    $tx = LedgerTransaction::query()->where('business_reference', 'fund_reservation:campaign:'.$campaign->id)->sole();
    expect($tx->type)->toBe(LedgerTransactionType::FundReservation);
    expect(AuditEvent::query()->where('action', 'campaign.approved')->where('entity_key', $campaign->id)->count())->toBe(1);
});

test('approval is refused when the advertiser balance cannot cover the budget, and nothing changes', function () {
    $advertiser = $this->fundedAdvertiser(1_000_000);
    $service = $this->campaignService();
    $campaign = $service->create($advertiser, $this->campaignInput('0.50', 10));
    $service->submitForReview($advertiser, $campaign);

    expect(campaignError(fn () => $service->approve($this->moderator(), $campaign)))
        ->toBe(CampaignErrorCode::InsufficientAdvertiserBalance);

    expect($campaign->fresh()->status)->toBe(CampaignStatus::PendingReview);
    expect($this->balanceOf($advertiser, 'advertising_available'))->toBe(1_000_000);
    expect(LedgerTransaction::query()->where('type', 'fund_reservation')->count())->toBe(0);
});

test('staff cannot approve their own campaign or without the moderate permission', function () {
    $staff = $this->moderator();
    $staff->profile()->create(['date_of_birth' => now()->subYears(30)->toDateString(), 'country_code' => 'NP']);
    $this->openCountry('NP');
    $staff = $staff->fresh();
    (new WalletAccountProvisioner)->provisionUserAccounts($staff);
    $this->fundAccount(WalletAccount::query()->where('user_id', $staff->id)->where('account_type', 'advertising_available')->sole(), 50_000_000);

    $service = $this->campaignService();
    $own = $service->create($staff, $this->campaignInput());
    $service->submitForReview($staff, $own);

    expect(campaignError(fn () => $service->approve($staff, $own)))->toBe(CampaignErrorCode::NotAllowed);

    $advertiser = $this->fundedAdvertiser();
    $campaign = $service->create($advertiser, $this->campaignInput());
    $service->submitForReview($advertiser, $campaign);

    expect(campaignError(fn () => $service->approve(User::factory()->create(), $campaign)))->toBe(CampaignErrorCode::NotAllowed);
    expect(campaignError(fn () => $service->approve($this->moderator('support-agent'), $campaign)))->toBe(CampaignErrorCode::NotAllowed);
});

test('staff can send a campaign back with a note, more than once', function () {
    $advertiser = $this->fundedAdvertiser();
    $service = $this->campaignService();
    $campaign = $service->create($advertiser, $this->campaignInput());
    $staff = $this->moderator();

    $service->submitForReview($advertiser, $campaign);
    $service->reject($staff, $campaign, 'Link is broken');
    expect($campaign->fresh()->status)->toBe(CampaignStatus::Draft);
    expect($campaign->fresh()->review_note)->toBe('Link is broken');

    $service->submitForReview($advertiser, $campaign);
    $service->reject($staff, $campaign, 'Still broken');

    expect(AuditEvent::query()->where('action', 'campaign.returned')->count())->toBe(2);
    expect(LedgerTransaction::count())->toBe(1); // only the fixture funding
});

test('a campaign can be approved only once', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);

    expect(campaignError(fn () => $this->campaignService()->approve($this->moderator(), $campaign)))
        ->toBe(CampaignErrorCode::InvalidState);
    expect(LedgerTransaction::query()->where('type', 'fund_reservation')->count())->toBe(1);
});

test('pause, resume and finish are the owner’s, and finishing releases the unclaimed budget', function () {
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $campaign = $this->activeCampaign($advertiser, '1.00', 5);
    $service = $this->campaignService();

    expect(campaignError(fn () => $service->pause($this->eligibleUser(), $campaign)))->toBe(CampaignErrorCode::NotAllowed);

    $service->pause($advertiser, $campaign);
    expect($campaign->fresh()->status)->toBe(CampaignStatus::Paused);
    $service->resume($advertiser, $campaign);
    expect($campaign->fresh()->status)->toBe(CampaignStatus::Active);

    $worker = $this->eligibleUser();
    $this->submissionService()->submit($worker, $campaign, 'done', null);

    $service->finish($advertiser, $campaign);

    // 4 unclaimed slots released; the pending submission's reward stays reserved.
    expect($campaign->fresh()->status)->toBe(CampaignStatus::Finished);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(1_000_000);
    expect($this->balanceOf($advertiser, 'advertising_available'))->toBe(9_000_000);

    expect(campaignError(fn () => $service->finish($advertiser, $campaign)))->toBe(CampaignErrorCode::InvalidState);
});

test('finishEnded closes campaigns past their end date and releases their budget once', function () {
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $service = $this->campaignService();
    $campaign = $service->create($advertiser, $this->campaignInput('1.00', 3, endsAt: now()->addDay()));
    $service->submitForReview($advertiser, $campaign);
    $service->approve($this->moderator(), $campaign);

    expect($service->finishEnded())->toBe(0);

    $later = now()->addDays(2);
    expect($service->finishEnded($later))->toBe(1);
    expect($service->finishEnded($later))->toBe(0);

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Finished);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(0);
    expect($this->balanceOf($advertiser, 'advertising_available'))->toBe(10_000_000);
});
