<?php

use App\Domain\Campaign\Enums\CampaignErrorCode;
use App\Domain\Campaign\Enums\SubmissionStatus;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Notification\Enums\NotificationType;
use App\Domain\Wallet\Models\LedgerTransaction;
use Illuminate\Support\Carbon;

// Review deadline (auto-approval) and the one "revise" round. The fee is
// off so amounts stay simple; PlatformFeeTest covers the fee itself.
beforeEach(function () {
    config(['campaigns.platform_fee_percent' => '0']);
});

afterEach(function () {
    Carbon::setTestNow();
});

function deadlineError(callable $action): ?CampaignErrorCode
{
    try {
        $action();
    } catch (CampaignException $exception) {
        return $exception->reason;
    }

    return null;
}

test('a campaign uses the default review time unless the advertiser picks one in range', function () {
    $advertiser = $this->fundedAdvertiser();
    $service = $this->campaignService();

    expect($service->create($advertiser, $this->campaignInput())->review_days)->toBe(3);

    expect($service->create($advertiser, $this->campaignInput(reviewDays: 7))->review_days)->toBe(7);
    expect(deadlineError(fn () => $service->create($advertiser, $this->campaignInput(reviewDays: 30))))->toBe(CampaignErrorCode::InvalidReviewDays);
    expect(deadlineError(fn () => $service->create($advertiser, $this->campaignInput(reviewDays: 0))))->toBe(CampaignErrorCode::InvalidReviewDays);
});

test('a new proof gets a review deadline from the campaign', function () {
    Carbon::setTestNow('2027-01-02 10:00:00');
    $campaign = $this->activeCampaign($this->fundedAdvertiser());
    Campaign::query()->whereKey($campaign->id)->update(['review_days' => 5]);

    $submission = $this->submissionService()->submit($this->eligibleUser(), $campaign->fresh(), 'done', null);

    expect($submission->review_due_at->toDateTimeString())->toBe('2027-01-07 10:00:00');
});

test('a proof past its review deadline is approved and paid by the scheduler', function () {
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $campaign = $this->activeCampaign($advertiser, '0.50', 10);
    $worker = $this->eligibleUser(accountAgeDays: 60);
    $submission = $this->submissionService()->submit($worker, $campaign, 'done', null);

    expect($this->submissionService()->approveOverdue(now()->addDays(2)))->toBe(0);
    expect($submission->fresh()->status)->toBe(SubmissionStatus::Pending);

    Carbon::setTestNow(now()->addDays(3)->addMinute());
    $this->artisan('campaigns:process')
        ->expectsOutput('Proofs approved after the review deadline: 1')
        ->assertSuccessful();

    $fresh = $submission->fresh();
    expect($fresh->status)->toBe(SubmissionStatus::Approved);
    expect($fresh->auto_approved)->toBeTrue();
    expect($fresh->reviewed_by)->toBeNull();
    expect($fresh->review_due_at)->toBeNull();
    expect($fresh->available_at)->not->toBeNull();
    expect($this->balanceOf($worker, 'earning_pending'))->toBe(500_000);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(4_500_000);
    expect($campaign->fresh()->approved_count)->toBe(1);
    expect(LedgerTransaction::query()->where('business_reference', 'submission_settlement:submission:'.$submission->id)->count())->toBe(1);

    // Running again changes nothing.
    expect($this->submissionService()->approveOverdue())->toBe(0);
    expect($this->balanceOf($worker, 'earning_pending'))->toBe(500_000);

    $notice = $worker->notifications()->where('type', NotificationType::SubmissionApproved->value)->first();
    expect($notice)->not->toBeNull();
    expect($notice->data['body'])->toContain('did not review it in time');
});

test('auto-approval also pays proofs on a campaign that finished or was paused', function () {
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $campaign = $this->activeCampaign($advertiser, '1.00', 4);
    $worker = $this->eligibleUser(accountAgeDays: 90);
    $submission = $this->submissionService()->submit($worker, $campaign, 'done', null);

    $this->campaignService()->finish($advertiser, $campaign);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(1_000_000);

    expect($this->submissionService()->approveOverdue(now()->addDays(4)))->toBe(1);
    expect($submission->fresh()->status)->toBe(SubmissionStatus::Approved);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(0);
    expect($this->balanceOf($advertiser, 'advertising_available'))->toBe(9_000_000);

    $this->submissionService()->matureDue(now()->addDays(15));
    expect($this->balanceOf($worker, 'earning_available'))->toBe(1_000_000);
    $this->artisan('wallet:reconcile')->assertSuccessful();
});

test('the last auto-approved slot finishes the campaign', function () {
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $campaign = $this->activeCampaign($advertiser, '1.00', 1);
    $this->submissionService()->submit($this->eligibleUser(), $campaign, 'done', null);

    $this->submissionService()->approveOverdue(now()->addDays(4));

    expect($campaign->fresh()->status->value)->toBe('finished');
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(0);
});

test('an advertiser can send a proof back once with a note', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser, '0.50', 2);
    $worker = $this->eligibleUser();
    $service = $this->submissionService();
    $submission = $service->submit($worker, $campaign, 'wrong screenshot', null);

    $sent = $service->requestRevision($advertiser, $submission, '  Please show the follow button.  ');

    expect($sent->status)->toBe(SubmissionStatus::RevisionRequested);
    expect($sent->revision_note)->toBe('Please show the follow button.');
    expect($sent->revision_count)->toBe(1);
    expect($sent->review_due_at)->toBeNull();
    expect((int) round($sent->revision_requested_at->diffInDays($sent->revision_due_at)))->toBe(3);
    expect($campaign->fresh()->slots_claimed)->toBe(1); // the worker keeps the slot

    // Not reviewable while it waits for the worker.
    expect(deadlineError(fn () => $service->approve($advertiser, $submission)))->toBe(CampaignErrorCode::InvalidState);
    expect($service->approveOverdue(now()->addDays(30)))->toBe(0);

    $notice = $worker->notifications()->where('type', NotificationType::SubmissionRevisionRequested->value)->first();
    expect($notice)->not->toBeNull();

    // The worker sends new proof; the review deadline starts again.
    $resent = $service->resubmit($worker, $submission, 'right screenshot', 'https://example.com/b.png');
    expect($resent->status)->toBe(SubmissionStatus::Pending);
    expect($resent->proof_text)->toBe('right screenshot');
    expect($resent->proof_url)->toBe('https://example.com/b.png');
    expect($resent->resubmitted_at)->not->toBeNull();
    expect($resent->review_due_at)->not->toBeNull();

    // Only once.
    expect(deadlineError(fn () => $service->requestRevision($advertiser, $submission, 'again')))->toBe(CampaignErrorCode::RevisionUsed);

    $service->approve($advertiser, $submission);
    expect($submission->fresh()->status)->toBe(SubmissionStatus::Approved);
});

test('only the worker can resubmit, and only while changes are asked for', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $worker = $this->eligibleUser();
    $service = $this->submissionService();
    $submission = $service->submit($worker, $campaign, 'first', null);

    expect(deadlineError(fn () => $service->resubmit($worker, $submission, 'early', null)))->toBe(CampaignErrorCode::InvalidState);

    $service->requestRevision($advertiser, $submission, 'Show your username.');

    expect(deadlineError(fn () => $service->resubmit($this->eligibleUser(), $submission, 'not mine', null)))->toBe(CampaignErrorCode::NotAllowed);
});

test('a worker cannot ask for changes on their own proof, and strangers cannot either', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $worker = $this->eligibleUser();
    $submission = $this->submissionService()->submit($worker, $campaign, 'first', null);

    expect(deadlineError(fn () => $this->submissionService()->requestRevision($worker, $submission, 'x')))->toBe(CampaignErrorCode::OwnSubmission);
    expect(deadlineError(fn () => $this->submissionService()->requestRevision($this->eligibleUser(), $submission, 'x')))->toBe(CampaignErrorCode::NotAllowed);
});

test('a missed revision deadline rejects the proof and frees the slot', function () {
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $campaign = $this->activeCampaign($advertiser, '1.00', 2);
    $worker = $this->eligibleUser();
    $service = $this->submissionService();
    $submission = $service->submit($worker, $campaign, 'first', null);
    $service->requestRevision($advertiser, $submission, 'Show your username.');

    Carbon::setTestNow(now()->addDays(3)->addMinute());

    expect(deadlineError(fn () => $service->resubmit($worker, $submission, 'late', null)))->toBe(CampaignErrorCode::RevisionExpired);

    $this->artisan('campaigns:process')
        ->expectsOutput('Revisions not sent in time: 1')
        ->assertSuccessful();

    $fresh = $submission->fresh();
    expect($fresh->status)->toBe(SubmissionStatus::Rejected);
    expect($fresh->rejection_reason)->toBe('No new proof was sent before the deadline.');
    expect($campaign->fresh()->slots_claimed)->toBe(0);
    // The campaign is still running, so the slot's budget stays reserved for the next worker.
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(2_000_000);
});

test('a missed revision on a finished campaign gives the advertiser the money back', function () {
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $campaign = $this->activeCampaign($advertiser, '1.00', 2);
    $service = $this->submissionService();
    $submission = $service->submit($this->eligibleUser(), $campaign, 'first', null);
    $service->requestRevision($advertiser, $submission, 'Show your username.');
    $this->campaignService()->finish($advertiser, $campaign);

    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(1_000_000);

    expect($service->expireRevisions(now()->addDays(4)))->toBe(1);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(0);
    expect($this->balanceOf($advertiser, 'advertising_available'))->toBe(10_000_000);
    $this->artisan('wallet:reconcile')->assertSuccessful();
});

test('a worker can still resubmit after the campaign finished, because the slot is reserved', function () {
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $campaign = $this->activeCampaign($advertiser, '1.00', 2);
    $worker = $this->eligibleUser(accountAgeDays: 90);
    $service = $this->submissionService();
    $submission = $service->submit($worker, $campaign, 'first', null);
    $service->requestRevision($advertiser, $submission, 'Show your username.');
    $this->campaignService()->finish($advertiser, $campaign);

    $service->resubmit($worker, $submission, 'second', null);
    $service->approve($advertiser, $submission);
    $service->matureDue(now()->addDays(8));

    expect($this->balanceOf($worker, 'earning_available'))->toBe(1_000_000);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(0);
    $this->artisan('wallet:reconcile')->assertSuccessful();
});

test('advertiser and moderator pages can send a proof back', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $worker = $this->eligibleUser();
    $submission = $this->submissionService()->submit($worker, $campaign, 'first', null);
    $stranger = $this->fundedAdvertiser();

    $this->actingAs($stranger)->post('/advertise/submissions/'.$submission->id.'/revise', ['reason' => 'Show it'])->assertNotFound();
    $this->actingAs($advertiser)->post('/advertise/submissions/'.$submission->id.'/revise', ['reason' => ''])->assertSessionHasErrors('reason');

    $this->actingAs($advertiser)->get('/advertise/reviews')->assertInertia(fn ($page) => $page
        ->where('submissions.0.canRevise', true)
        ->where('submissions.0.reviewDueAt', fn ($value) => is_string($value)));

    $this->actingAs($advertiser)->post('/advertise/submissions/'.$submission->id.'/revise', ['reason' => 'Show the follow button'])
        ->assertRedirect()
        ->assertSessionHas('status', 'submission-sent-back');

    expect($submission->fresh()->status)->toBe(SubmissionStatus::RevisionRequested);

    // The worker sees the note and a resubmit form on the task page.
    $this->actingAs($worker)->get('/tasks/'.$campaign->id)->assertInertia(fn ($page) => $page
        ->where('submission.status', 'revision_requested')
        ->where('submission.revisionNote', 'Show the follow button')
        ->where('submission.canResubmit', true));

    $this->actingAs($worker)->post('/tasks/'.$campaign->id.'/submissions/resubmit', ['proof_text' => 'Now with the button'])
        ->assertRedirect('/tasks/'.$campaign->id);

    expect($submission->fresh()->status)->toBe(SubmissionStatus::Pending);

    // Staff can send back a different proof from the moderation queue.
    $other = $this->submissionService()->submit($this->eligibleUser(), $campaign, 'second', null);
    $moderator = $this->moderator();

    $this->actingAs($moderator)->get('/admin/submissions?status=pending')->assertOk();
    $this->actingAs($moderator)->post('/admin/submissions/'.$other->id.'/revise', ['reason' => 'Blurry screenshot'])->assertRedirect();

    expect($other->fresh()->status)->toBe(SubmissionStatus::RevisionRequested);
    $this->actingAs($moderator)->get('/admin/submissions?status=revision_requested')
        ->assertInertia(fn ($page) => $page->where('filter', 'revision_requested')->has('submissions', 1));
});

test('copying a campaign keeps its review time and screenshot count', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->campaignService()->create($advertiser, $this->campaignInput(reviewDays: 6, proofImagesRequired: 2));

    $copy = $this->campaignService()->duplicate($advertiser, $campaign);

    expect($copy->review_days)->toBe(6);
    expect($copy->proof_images_required)->toBe(2);
});
