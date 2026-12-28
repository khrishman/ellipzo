<?php

use App\Domain\Campaign\Enums\CampaignStatus;
use App\Domain\Campaign\Enums\SubmissionStatus;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Models\User;

// ---------------------------------------------------------------------
// Worker pages
// ---------------------------------------------------------------------

test('guests are sent to log in', function (string $url) {
    $this->get($url)->assertRedirect('/login');
})->with(['/tasks', '/submissions', '/advertise/campaigns', '/advertise/reviews']);

test('the task list shows open tasks the worker can do and hides the rest', function () {
    $advertiser = $this->fundedAdvertiser();
    $open = $this->activeCampaign($advertiser, '0.75', 3);
    $draft = $this->campaignService()->create($advertiser, $this->campaignInput(title: 'Draft task'));
    $worker = $this->eligibleUser();

    $this->actingAs($worker)->get('/tasks')->assertInertia(fn ($page) => $page
        ->component('tasks/index')
        ->where('blockedReason', null)
        ->has('tasks', 1)
        ->where('tasks.0.id', $open->id)
        ->where('tasks.0.reward.formatted', '0.75')
        ->where('tasks.0.slotsLeft', 3));

    $this->actingAs($worker)->get('/tasks/'.$draft->id)->assertNotFound();
    $this->actingAs($advertiser)->get('/tasks')->assertInertia(fn ($page) => $page->has('tasks', 0));
});

test('a worker sends proof through the task page and then sees their submission', function () {
    $campaign = $this->activeCampaign($this->fundedAdvertiser());
    $worker = $this->eligibleUser();

    $this->actingAs($worker)->get('/tasks/'.$campaign->id)
        ->assertInertia(fn ($page) => $page->component('tasks/show')->where('canSubmit', true)->where('submission', null));

    $this->actingAs($worker)
        ->post('/tasks/'.$campaign->id.'/submissions', ['proof_text' => 'Followed as @ram', 'proof_url' => 'https://example.com/a.png'])
        ->assertRedirect('/tasks/'.$campaign->id);

    $this->actingAs($worker)->get('/tasks/'.$campaign->id)
        ->assertInertia(fn ($page) => $page->where('canSubmit', false)->where('submission.status', 'pending'));

    $this->actingAs($worker)->post('/tasks/'.$campaign->id.'/submissions', ['proof_text' => 'again'])
        ->assertSessionHasErrors(['task' => 'You have already submitted proof for this task.']);

    $this->actingAs($worker)->get('/submissions')
        ->assertInertia(fn ($page) => $page->component('submissions/index')->has('submissions', 1)->where('balances.pending.formatted', '0.00'));
});

test('proof is required and links must be web addresses', function () {
    $campaign = $this->activeCampaign($this->fundedAdvertiser());

    $this->actingAs($this->eligibleUser())
        ->post('/tasks/'.$campaign->id.'/submissions', ['proof_text' => '', 'proof_url' => 'javascript:alert(1)'])
        ->assertSessionHasErrors(['proof_text', 'proof_url']);

    expect(CampaignSubmission::count())->toBe(0);
});

// ---------------------------------------------------------------------
// Advertiser pages
// ---------------------------------------------------------------------

test('an advertiser creates a draft from the form and sends it for review', function () {
    $advertiser = $this->fundedAdvertiser();
    $this->openCountry('IN');

    $this->actingAs($advertiser)->get('/advertise/campaigns/create')->assertInertia(fn ($page) => $page
        ->component('advertise/campaigns/form')
        ->where('campaign', null));

    $response = $this->actingAs($advertiser)->post('/advertise/campaigns', [
        'title' => 'Like our post',
        'instructions' => 'Like the pinned post.',
        'proof_instructions' => 'Your username.',
        'task_url' => 'https://example.com/post',
        'reward' => '0.20',
        'slots' => 50,
        'ends_at' => now()->addWeek()->toIso8601String(),
        'countries' => ['IN', 'NP'],
    ]);

    $campaign = Campaign::query()->sole();
    $response->assertRedirect('/advertise/campaigns/'.$campaign->id);
    expect($campaign->budget_atomic)->toBe(11_000_000); // 50 x (0.20 reward + 0.02 platform fee)
    expect($campaign->status)->toBe(CampaignStatus::Draft);

    $this->actingAs($advertiser)->post('/advertise/campaigns/'.$campaign->id.'/submit')->assertRedirect('/advertise/campaigns/'.$campaign->id);
    expect($campaign->fresh()->status)->toBe(CampaignStatus::PendingReview);
});

test('the campaign form rejects bad amounts', function () {
    $advertiser = $this->fundedAdvertiser();

    $this->actingAs($advertiser)->post('/advertise/campaigns', [
        'title' => 'x', 'instructions' => 'x', 'proof_instructions' => 'x',
        'reward' => '1e5', 'slots' => 0,
    ])->assertSessionHasErrors(['reward', 'slots']);

    $this->actingAs($advertiser)->post('/advertise/campaigns', [
        'title' => 'x', 'instructions' => 'x', 'proof_instructions' => 'x',
        'reward' => '500', 'slots' => 1,
    ])->assertSessionHasErrors(['campaign' => 'The reward per task is outside the allowed range.']);

    expect(Campaign::count())->toBe(0);
});

test('another user cannot see or change someone else’s campaign', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $other = $this->eligibleUser();

    $this->actingAs($other)->get('/advertise/campaigns/'.$campaign->id)->assertNotFound();
    $this->actingAs($other)->get('/advertise/campaigns/'.$campaign->id.'/edit')->assertNotFound();
    $this->actingAs($other)->post('/advertise/campaigns/'.$campaign->id.'/pause')->assertNotFound();
    $this->actingAs($other)->post('/advertise/campaigns/'.$campaign->id.'/finish')->assertNotFound();

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Active);
});

test('an advertiser reviews submissions only on their own campaigns', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $submission = $this->submissionService()->submit($this->eligibleUser(), $campaign, 'done', null);
    $stranger = $this->fundedAdvertiser();

    $this->actingAs($stranger)->post('/advertise/submissions/'.$submission->id.'/approve')->assertNotFound();
    $this->actingAs($stranger)->get('/advertise/reviews')->assertInertia(fn ($page) => $page->has('submissions', 0));

    $this->actingAs($advertiser)->get('/advertise/reviews')->assertInertia(fn ($page) => $page
        ->component('advertise/reviews/index')
        ->has('submissions', 1)
        ->where('submissions.0.worker.name', null)
        ->where('submissions.0.worker.email', null));

    $this->actingAs($advertiser)->post('/advertise/submissions/'.$submission->id.'/reject', ['reason' => ''])->assertSessionHasErrors('reason');
    $this->actingAs($advertiser)->post('/advertise/submissions/'.$submission->id.'/approve')->assertRedirect();

    expect($submission->fresh()->status)->toBe(SubmissionStatus::Approved);
});

// ---------------------------------------------------------------------
// Staff pages
// ---------------------------------------------------------------------

test('admin campaign and submission pages need their permissions', function (string $method, string $url) {
    $user = $this->eligibleUser();

    $this->actingAs($user)->{$method}($url)->assertForbidden();
})->with([
    ['get', '/admin/campaigns'],
    ['get', '/admin/submissions'],
    ['post', '/admin/campaigns/01jxxxxxxxxxxxxxxxxxxxxxxx/approve'],
    ['post', '/admin/submissions/01jxxxxxxxxxxxxxxxxxxxxxxx/approve'],
]);

test('a moderator approves a campaign from the review queue', function () {
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $service = $this->campaignService();
    $campaign = $service->create($advertiser, $this->campaignInput('1.00', 5));
    $service->submitForReview($advertiser, $campaign);
    $staff = $this->moderator();

    $this->actingAs($staff)->get('/admin/campaigns')->assertInertia(fn ($page) => $page
        ->component('admin/campaigns/index')
        ->where('filter', 'pending_review')
        ->has('campaigns', 1));

    $this->actingAs($staff)->get('/admin/campaigns/'.$campaign->id)->assertInertia(fn ($page) => $page
        ->component('admin/campaigns/show')
        ->where('canReview', true)
        ->where('balanceCoversBudget', true)
        ->where('advertiserBalance.formatted', '10.00'));

    $this->actingAs($staff)->post('/admin/campaigns/'.$campaign->id.'/approve')->assertRedirect();

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Active);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(5_500_000); // rewards plus the 10% platform fee
});

test('a moderator sees worker details and can reject a submission', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $worker = $this->eligibleUser();
    $submission = $this->submissionService()->submit($worker, $campaign, 'done', null);
    $staff = $this->moderator();

    $this->actingAs($staff)->get('/admin/submissions')->assertInertia(fn ($page) => $page
        ->component('admin/submissions/index')
        ->has('submissions', 1)
        ->where('submissions.0.worker.email', $worker->email));

    $this->actingAs($staff)->post('/admin/submissions/'.$submission->id.'/reject', ['reason' => 'Fake screenshot'])->assertRedirect();

    expect($submission->fresh()->status)->toBe(SubmissionStatus::Rejected);
});

test('a finance operator without campaigns.moderate cannot approve campaigns', function () {
    $staff = $this->moderator('finance-operator');

    $this->actingAs($staff)->get('/admin/campaigns')->assertForbidden();
    expect($staff->can('campaigns.moderate'))->toBeFalse();
    expect(User::role('moderator')->count())->toBe(0);
});
