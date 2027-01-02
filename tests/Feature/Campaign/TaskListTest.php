<?php

use App\Domain\Campaign\Data\LiveCampaignChanges;
use App\Domain\Campaign\Enums\CampaignErrorCode;
use App\Domain\Campaign\Enums\WorkerAudience;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Campaign\Models\Campaign;

beforeEach(function () {
    config(['campaigns.platform_fee_percent' => '0']);
});

test('workers can search, sort and page through tasks', function () {
    $advertiser = $this->fundedAdvertiser(1_000_000_000);
    $service = $this->campaignService();
    $moderator = $this->moderator();

    foreach (['Follow our page' => '0.30', 'Review our app' => '0.90', 'Follow our shop' => '0.10'] as $title => $reward) {
        $c = $service->create($advertiser, $this->campaignInput($reward, 5, title: $title, endsAt: $reward === '0.10' ? now()->addDay() : null));
        $service->submitForReview($advertiser, $c);
        $service->approve($moderator, $c);
    }

    $worker = $this->eligibleUser();

    $this->actingAs($worker)->get('/tasks')->assertInertia(fn ($page) => $page
        ->has('tasks', 3)
        ->where('tasks.0.title', 'Review our app')
        ->where('filters.sort', 'reward')
        ->where('pagination.total', 3));

    // Matches titles and steps ("Open the page and follow it." is in every one).
    $this->actingAs($worker)->get('/tasks?q=review')->assertInertia(fn ($page) => $page
        ->has('tasks', 1)
        ->where('filters.q', 'review'));
    $this->actingAs($worker)->get('/tasks?q=follow')->assertInertia(fn ($page) => $page->has('tasks', 3));

    $this->actingAs($worker)->get('/tasks?sort=ending')->assertInertia(fn ($page) => $page
        ->where('tasks.0.title', 'Follow our shop'));

    $this->actingAs($worker)->get('/tasks?sort=nonsense')->assertInertia(fn ($page) => $page->where('filters.sort', 'reward'));
});

test('a daily limit stops new submissions for the rest of the day', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser, '0.50', 10);
    $this->campaignService()->changeLive($advertiser, $campaign, new LiveCampaignChanges(0, null, [], WorkerAudience::Everyone, 0, dailyLimit: 2));

    $this->submissionService()->submit($this->eligibleUser(), $campaign, 'done', null);
    $this->submissionService()->submit($this->eligibleUser(), $campaign, 'done', null);

    $third = $this->eligibleUser();
    $this->actingAs($third)->get('/tasks')->assertInertia(fn ($page) => $page->has('tasks', 0));

    try {
        $this->submissionService()->submit($third, $campaign, 'done', null);
        $this->fail('The daily limit should have stopped this submission.');
    } catch (CampaignException $exception) {
        expect($exception->reason)->toBe(CampaignErrorCode::DailyLimitReached);
    }

    $this->travel(1)->days();

    $this->actingAs($third)->get('/tasks')->assertInertia(fn ($page) => $page->has('tasks', 1));
    $this->submissionService()->submit($third, $campaign, 'done', null);
    expect($campaign->fresh()->slots_claimed)->toBe(3);
});

test('a daily limit can be set on a draft from the form', function () {
    $advertiser = $this->fundedAdvertiser();

    $this->actingAs($advertiser)->post('/advertise/campaigns', [
        'title' => 'Slow task',
        'instructions' => 'Do it.',
        'proof_instructions' => 'Send it.',
        'reward' => '0.20',
        'slots' => 30,
        'daily_limit' => 5,
    ])->assertRedirect();

    expect(Campaign::sole()->daily_limit)->toBe(5);
});
