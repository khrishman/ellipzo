<?php

use App\Domain\Campaign\Enums\SubmissionStatus;
use App\Domain\Campaign\Models\CampaignSubmission;

beforeEach(function () {
    config(['campaigns.platform_fee_percent' => '0']);
});

test('an advertiser approves several submissions at once and others’ ids are skipped', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser, '0.50', 5);
    $otherCampaign = $this->activeCampaign($this->fundedAdvertiser(), '0.50', 5);

    $mine = collect(range(1, 3))->map(fn () => $this->submissionService()->submit($this->eligibleUser(), $campaign, 'done', null));
    $notMine = $this->submissionService()->submit($this->eligibleUser(), $otherCampaign, 'done', null);

    $this->actingAs($advertiser)->post('/advertise/submissions/bulk', [
        'ids' => [...$mine->pluck('id')->all(), $notMine->id],
        'action' => 'approve',
    ])->assertSessionHas('bulkResult', ['done' => 3, 'skipped' => 1]);

    expect(CampaignSubmission::query()->where('status', 'approved')->count())->toBe(3);
    expect($notMine->fresh()->status)->toBe(SubmissionStatus::Pending);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(1_000_000);
});

test('a bulk rejection needs a reason, and it goes to every worker', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser, '0.50', 5);
    $ids = collect(range(1, 2))->map(fn () => $this->submissionService()->submit($this->eligibleUser(), $campaign, 'done', null)->id)->all();

    $this->actingAs($advertiser)->post('/advertise/submissions/bulk', ['ids' => $ids, 'action' => 'reject'])
        ->assertSessionHasErrors('reason');

    $this->actingAs($advertiser)->post('/advertise/submissions/bulk', ['ids' => $ids, 'action' => 'reject', 'reason' => 'No screenshot'])
        ->assertSessionHas('bulkResult', ['done' => 2, 'skipped' => 0]);

    expect(CampaignSubmission::query()->where('rejection_reason', 'No screenshot')->count())->toBe(2);
    expect($campaign->fresh()->slots_claimed)->toBe(0);
});

test('staff bulk review needs the moderate permission and skips what has already moved on', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser, '0.50', 5);
    $first = $this->submissionService()->submit($this->eligibleUser(), $campaign, 'done', null);
    $second = $this->submissionService()->submit($this->eligibleUser(), $campaign, 'done', null);
    $this->submissionService()->approve($advertiser, $first);

    $this->actingAs($this->eligibleUser())->post('/admin/submissions/bulk', ['ids' => [$second->id], 'action' => 'approve'])
        ->assertForbidden();

    $staff = $this->moderator();
    $this->actingAs($staff)->post('/admin/submissions/bulk', ['ids' => [$first->id, $second->id], 'action' => 'approve'])
        ->assertSessionHas('bulkResult', ['done' => 1, 'skipped' => 1]);

    expect($second->fresh()->status)->toBe(SubmissionStatus::Approved);
});
