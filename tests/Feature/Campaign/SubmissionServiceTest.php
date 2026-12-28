<?php

use App\Domain\Campaign\Enums\CampaignErrorCode;
use App\Domain\Campaign\Enums\CampaignStatus;
use App\Domain\Campaign\Enums\SubmissionStatus;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Wallet\Models\LedgerTransaction;
use App\Models\AuditEvent;
use Illuminate\Support\Carbon;

// These tests cover the campaign mechanics with the platform fee off.
// PlatformFeeTest covers the fee itself.
beforeEach(function () {
    config(['campaigns.platform_fee_percent' => '0']);
});

function submissionError(callable $action): ?CampaignErrorCode
{
    try {
        $action();
    } catch (CampaignException $exception) {
        return $exception->reason;
    }

    return null;
}

test('a worker submits proof and takes a slot', function () {
    $campaign = $this->activeCampaign($this->fundedAdvertiser(), '0.50', 3);
    $worker = $this->eligibleUser();

    $submission = $this->submissionService()->submit($worker, $campaign, '  @worker  ', 'https://example.com/proof.png');

    expect($submission->status)->toBe(SubmissionStatus::Pending);
    expect($submission->proof_text)->toBe('@worker');
    expect($submission->reward_atomic)->toBe(500_000);
    expect($campaign->fresh()->slots_claimed)->toBe(1);
});

test('one submission per worker per task', function () {
    $campaign = $this->activeCampaign($this->fundedAdvertiser());
    $worker = $this->eligibleUser();
    $service = $this->submissionService();

    $service->submit($worker, $campaign, 'first', null);

    expect(submissionError(fn () => $service->submit($worker, $campaign, 'second', null)))->toBe(CampaignErrorCode::AlreadySubmitted);
    expect(CampaignSubmission::count())->toBe(1);
    expect($campaign->fresh()->slots_claimed)->toBe(1);
});

test('a rejected worker still cannot submit the same task again', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $worker = $this->eligibleUser();
    $service = $this->submissionService();

    $submission = $service->submit($worker, $campaign, 'first', null);
    $service->reject($advertiser, $submission, 'Wrong account');

    expect(submissionError(fn () => $service->submit($worker, $campaign, 'again', null)))->toBe(CampaignErrorCode::AlreadySubmitted);
});

test('slots cannot be oversold', function () {
    $campaign = $this->activeCampaign($this->fundedAdvertiser(), '0.50', 2);
    $service = $this->submissionService();

    $service->submit($this->eligibleUser(), $campaign, 'a', null);
    $service->submit($this->eligibleUser(), $campaign, 'b', null);

    expect(submissionError(fn () => $service->submit($this->eligibleUser(), $campaign, 'c', null)))->toBe(CampaignErrorCode::NoSlotsLeft);
    expect($campaign->fresh()->slots_claimed)->toBe(2);
});

test('an advertiser cannot do their own task', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);

    expect(submissionError(fn () => $this->submissionService()->submit($advertiser, $campaign, 'me', null)))->toBe(CampaignErrorCode::OwnCampaign);
});

test('country targeting is enforced', function () {
    $this->openCountry('IN');
    $campaign = $this->activeCampaign($this->fundedAdvertiser(), countries: ['IN']);

    expect(submissionError(fn () => $this->submissionService()->submit($this->eligibleUser('NP'), $campaign, 'x', null)))
        ->toBe(CampaignErrorCode::CountryNotTargeted);

    expect($this->submissionService()->submit($this->eligibleUser('IN'), $campaign, 'x', null)->status)->toBe(SubmissionStatus::Pending);
});

test('workers from countries with earning switched off cannot submit', function () {
    $campaign = $this->activeCampaign($this->fundedAdvertiser());
    $worker = $this->eligibleUser('BD');
    $this->openCountry('BD', earning: false);

    expect(submissionError(fn () => $this->submissionService()->submit($worker, $campaign, 'x', null)))->toBe(CampaignErrorCode::EarningUnavailable);
});

test('paused, unstarted and ended campaigns take no submissions', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $service = $this->submissionService();

    $this->campaignService()->pause($advertiser, $campaign);
    expect(submissionError(fn () => $service->submit($this->eligibleUser(), $campaign, 'x', null)))->toBe(CampaignErrorCode::NotOpen);

    $later = $this->campaignService()->create($advertiser, $this->campaignInput(startsAt: now()->addDay(), endsAt: now()->addDays(3)));
    $this->campaignService()->submitForReview($advertiser, $later);
    $this->campaignService()->approve($this->moderator(), $later);
    expect(submissionError(fn () => $service->submit($this->eligibleUser(), $later, 'x', null)))->toBe(CampaignErrorCode::NotOpen);

    Carbon::setTestNow(now()->addDays(4));
    expect(submissionError(fn () => $service->submit($this->eligibleUser(), $later, 'x', null)))->toBe(CampaignErrorCode::NotOpen);
    Carbon::setTestNow();
});

test('approving credits the worker’s pending earnings from the campaign reservation', function () {
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $campaign = $this->activeCampaign($advertiser, '0.50', 10);
    $worker = $this->eligibleUser(accountAgeDays: 60);

    $submission = $this->submissionService()->submit($worker, $campaign, 'done', null);
    $approved = $this->submissionService()->approve($advertiser, $submission);

    expect($approved->status)->toBe(SubmissionStatus::Approved);
    expect((int) round($approved->reviewed_at->diffInDays($approved->available_at)))->toBe(7);
    expect($this->balanceOf($worker, 'earning_pending'))->toBe(500_000);
    expect($this->balanceOf($worker, 'earning_available'))->toBe(0);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(4_500_000);
    expect($campaign->fresh()->approved_count)->toBe(1);
    expect(LedgerTransaction::query()->where('business_reference', 'submission_settlement:submission:'.$submission->id)->count())->toBe(1);
    expect(AuditEvent::query()->where('entity_type', 'campaign_submission')->count())->toBe(0); // advertiser review, not staff
});

test('accounts younger than 30 days wait 14 days', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $worker = $this->eligibleUser(accountAgeDays: 5);

    $approved = $this->submissionService()->approve($advertiser, $this->submissionService()->submit($worker, $campaign, 'done', null));

    expect((int) round($approved->reviewed_at->diffInDays($approved->available_at)))->toBe(14);
});

test('a submission can be reviewed only once', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $submission = $this->submissionService()->submit($this->eligibleUser(), $campaign, 'done', null);

    $this->submissionService()->approve($advertiser, $submission);

    expect(submissionError(fn () => $this->submissionService()->approve($advertiser, $submission)))->toBe(CampaignErrorCode::InvalidState);
    expect(submissionError(fn () => $this->submissionService()->reject($advertiser, $submission, 'no')))->toBe(CampaignErrorCode::InvalidState);
    expect(LedgerTransaction::query()->where('type', 'submission_settlement')->count())->toBe(1);
});

test('only the advertiser or staff with submissions.moderate can review, and staff reviews are audited', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $submission = $this->submissionService()->submit($this->eligibleUser(), $campaign, 'done', null);

    expect(submissionError(fn () => $this->submissionService()->approve($this->eligibleUser(), $submission)))->toBe(CampaignErrorCode::NotAllowed);
    expect(submissionError(fn () => $this->submissionService()->approve($this->moderator('finance-operator'), $submission)))->toBe(CampaignErrorCode::NotAllowed);

    $staff = $this->moderator();
    $this->submissionService()->reject($staff, $submission, 'Proof is a stock photo');

    $audit = AuditEvent::query()->where('action', 'submission.rejected')->sole();
    expect($audit->entity_key)->toBe($submission->id);
    expect($audit->reason)->toBe('Proof is a stock photo');
});

test('rejecting frees the slot while the campaign runs and keeps the reservation', function () {
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $campaign = $this->activeCampaign($advertiser, '1.00', 2);
    $submission = $this->submissionService()->submit($this->eligibleUser(), $campaign, 'done', null);

    $rejected = $this->submissionService()->reject($advertiser, $submission, 'Not followed');

    expect($rejected->status)->toBe(SubmissionStatus::Rejected);
    expect($rejected->rejection_reason)->toBe('Not followed');
    expect($campaign->fresh()->slots_claimed)->toBe(0);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(2_000_000);
});

test('rejecting after the campaign finished gives that reward back to the advertiser', function () {
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $campaign = $this->activeCampaign($advertiser, '1.00', 3);
    $submission = $this->submissionService()->submit($this->eligibleUser(), $campaign, 'done', null);
    $this->campaignService()->finish($advertiser, $campaign);

    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(1_000_000);

    $this->submissionService()->reject($advertiser, $submission, 'Late check failed');

    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(0);
    expect($this->balanceOf($advertiser, 'advertising_available'))->toBe(10_000_000);
});

test('approving the last slot finishes the campaign with nothing left reserved', function () {
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $campaign = $this->activeCampaign($advertiser, '1.00', 2);
    $service = $this->submissionService();

    $a = $service->submit($this->eligibleUser(), $campaign, 'a', null);
    $b = $service->submit($this->eligibleUser(), $campaign, 'b', null);
    $service->approve($advertiser, $a);
    $service->approve($advertiser, $b);

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Finished);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(0);
    expect($this->balanceOf($advertiser, 'advertising_available'))->toBe(8_000_000);
});

test('matureDue moves rewards to available after the hold period, exactly once', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser, '0.50', 5);
    $worker = $this->eligibleUser(accountAgeDays: 90);
    $submission = $this->submissionService()->approve($advertiser, $this->submissionService()->submit($worker, $campaign, 'done', null));

    expect($this->submissionService()->matureDue(now()->addDays(6)))->toBe(0);
    expect($this->balanceOf($worker, 'earning_pending'))->toBe(500_000);

    $later = now()->addDays(7)->addMinute();
    expect($this->submissionService()->matureDue($later))->toBe(1);
    expect($this->submissionService()->matureDue($later))->toBe(0);

    expect($this->balanceOf($worker, 'earning_pending'))->toBe(0);
    expect($this->balanceOf($worker, 'earning_available'))->toBe(500_000);
    expect($submission->fresh()->matured_at)->not->toBeNull();
    expect(LedgerTransaction::query()->where('business_reference', 'earning_maturity:submission:'.$submission->id)->count())->toBe(1);
});

test('the campaigns:process command finishes ended campaigns and releases matured rewards', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser, '0.50', 5);
    $worker = $this->eligibleUser(accountAgeDays: 90);
    $this->submissionService()->approve($advertiser, $this->submissionService()->submit($worker, $campaign, 'done', null));

    Carbon::setTestNow(now()->addDays(8));
    $this->artisan('campaigns:process')
        ->expectsOutput('Campaigns finished: 0')
        ->expectsOutput('Rewards released: 1')
        ->assertSuccessful();
    Carbon::setTestNow();

    expect($this->balanceOf($worker, 'earning_available'))->toBe(500_000);
});

test('a full campaign lifecycle leaves the ledger balanced and reconcilable', function () {
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $campaign = $this->activeCampaign($advertiser, '1.00', 4);
    $service = $this->submissionService();
    $workers = [$this->eligibleUser(accountAgeDays: 90), $this->eligibleUser(accountAgeDays: 90), $this->eligibleUser(accountAgeDays: 90)];

    $a = $service->submit($workers[0], $campaign, 'a', null);
    $b = $service->submit($workers[1], $campaign, 'b', null);
    $c = $service->submit($workers[2], $campaign, 'c', null);
    $service->approve($advertiser, $a);
    $service->reject($advertiser, $b, 'no');
    $this->campaignService()->finish($advertiser, $campaign);
    $service->approve($advertiser, $c);
    $service->matureDue(now()->addDays(8));

    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(0);
    expect($this->balanceOf($advertiser, 'advertising_available'))->toBe(8_000_000);
    expect($this->balanceOf($workers[0], 'earning_available'))->toBe(1_000_000);
    expect($this->balanceOf($workers[1], 'earning_available'))->toBe(0);
    expect($this->balanceOf($workers[2], 'earning_available'))->toBe(1_000_000);

    $this->artisan('wallet:reconcile')->assertSuccessful();
});
