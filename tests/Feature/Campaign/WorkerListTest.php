<?php

use App\Domain\Campaign\Data\CampaignInput;
use App\Domain\Campaign\Data\LiveCampaignChanges;
use App\Domain\Campaign\Enums\CampaignErrorCode;
use App\Domain\Campaign\Enums\WorkerAudience;
use App\Domain\Campaign\Enums\WorkerListType;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Campaign\Models\AdvertiserWorkerListEntry;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Services\WorkerListService;
use App\Domain\Campaign\Services\WorkerStats;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Models\User;

beforeEach(function () {
    config(['campaigns.platform_fee_percent' => '0']);
});

function listError(callable $action): ?CampaignErrorCode
{
    try {
        $action();
    } catch (CampaignException $exception) {
        return $exception->reason;
    }

    return null;
}

/** Gives $worker $approved approved and $rejected rejected tasks on throwaway campaigns. */
function giveTrackRecord(object $test, User $worker, int $approved, int $rejected = 0): void
{
    (function () use ($worker, $approved, $rejected): void {
        $test = $this;
        $advertiser = $test->fundedAdvertiser(1_000_000_000);
        $campaign = $test->activeCampaign($advertiser, '0.10', $approved + $rejected + 1);

        for ($i = 0; $i < $approved + $rejected; $i++) {
            // One submission per worker per campaign, so each task needs its own campaign.
            $c = $i === 0 ? $campaign : $test->activeCampaign($advertiser, '0.10', 1);
            $submission = $test->submissionService()->submit($worker, $c, 'done', null);

            $i < $approved
                ? $test->submissionService()->approve($advertiser, $submission)
                : $test->submissionService()->reject($advertiser, $submission, 'Not done');
        }
    })->call($test);
}

test('levels follow approved tasks and the approval rate', function () {
    $stats = app(WorkerStats::class);

    expect($stats->build(0, 0)->level)->toBe(0);
    expect($stats->build(0, 0)->approvalRateBps)->toBeNull();
    expect($stats->build(9, 0)->level)->toBe(0);
    expect($stats->build(10, 0)->level)->toBe(1);
    expect($stats->build(10, 3)->level)->toBe(0); // 76% approved
    expect($stats->build(50, 5)->level)->toBe(2); // 90.9%
    expect($stats->build(200, 20)->level)->toBe(2); // 90.9%, below level 3's 95%
    expect($stats->build(200, 10)->level)->toBe(3);
    expect($stats->build(200, 10)->nextLevel)->toBeNull();
    expect($stats->build(12, 0)->nextLevel)->toBe(['level' => 2, 'approved' => 50, 'approvalRate' => 90]);
});

test('worker stats count approved, rejected and pending submissions', function () {
    $worker = $this->eligibleUser();
    giveTrackRecord($this, $worker, approved: 2, rejected: 1);

    $stats = app(WorkerStats::class)->for($worker->id);

    expect($stats->approved)->toBe(2);
    expect($stats->rejected)->toBe(1);
    expect($stats->approvalRatePercent())->toBe(66);
});

test('an advertiser blocks a worker from a submission and the worker loses their tasks', function () {
    $advertiser = $this->fundedAdvertiser();
    $first = $this->activeCampaign($advertiser);
    $second = $this->activeCampaign($advertiser);
    $otherAdvertisersTask = $this->activeCampaign($this->fundedAdvertiser());
    $worker = $this->eligibleUser();

    $submission = $this->submissionService()->submit($worker, $first, 'done', null);

    $this->actingAs($this->eligibleUser())
        ->post('/advertise/submissions/'.$submission->id.'/worker-list', ['list' => 'blocked'])
        ->assertNotFound();

    $this->actingAs($advertiser)
        ->post('/advertise/submissions/'.$submission->id.'/worker-list', ['list' => 'blocked'])
        ->assertSessionHasNoErrors();

    expect(AdvertiserWorkerListEntry::sole()->list)->toBe(WorkerListType::Blocked);

    $this->actingAs($worker)->get('/tasks')->assertInertia(fn ($page) => $page
        ->has('tasks', 1)
        ->where('tasks.0.id', $otherAdvertisersTask->id));
    $this->actingAs($worker)->get('/tasks/'.$second->id)->assertNotFound();

    expect(listError(fn () => $this->submissionService()->submit($worker, $second, 'done', null)))
        ->toBe(CampaignErrorCode::WorkerNotAllowed);

    // Proof sent before the block is still reviewed as usual.
    $this->submissionService()->approve($advertiser, $submission);
    expect($submission->fresh()->status->value)->toBe('approved');
});

test('favourites-only campaigns are for favourites, and lists move a worker rather than duplicate', function () {
    $advertiser = $this->fundedAdvertiser();
    $open = $this->activeCampaign($advertiser);
    $favouritesOnly = $this->activeCampaign($advertiser);
    $this->campaignService()->changeLive($advertiser, $favouritesOnly, new LiveCampaignChanges(0, null, [], WorkerAudience::Favourites, 0));
    $worker = $this->eligibleUser();
    $lists = app(WorkerListService::class);

    expect(listError(fn () => $this->submissionService()->submit($worker, $favouritesOnly, 'done', null)))
        ->toBe(CampaignErrorCode::WorkerNotAllowed);

    $submission = $this->submissionService()->submit($worker, $open, 'done', null);

    $lists->addFromSubmission($advertiser, $submission, WorkerListType::Blocked);
    $lists->addFromSubmission($advertiser, $submission, WorkerListType::Favourite);

    expect(AdvertiserWorkerListEntry::count())->toBe(1);
    expect(AdvertiserWorkerListEntry::sole()->list)->toBe(WorkerListType::Favourite);

    $this->actingAs($worker)->get('/tasks')->assertInertia(fn ($page) => $page
        ->has('tasks', 1)
        ->where('tasks.0.id', $favouritesOnly->id));

    expect(listError(fn () => $this->submissionService()->submit($worker, $favouritesOnly, 'done', null)))->toBeNull();
});

test('a minimum level keeps lower-level workers out', function () {
    $advertiser = $this->fundedAdvertiser();
    $service = $this->campaignService();
    $campaign = $service->create($advertiser, new CampaignInput(
        title: 'Level 1 task',
        instructions: 'Do it.',
        proofInstructions: 'Send it.',
        taskUrl: null,
        reward: Money::fromDecimalString('0.50', Currency::USD),
        slots: 5,
        startsAt: null,
        endsAt: null,
        countryCodes: [],
        minWorkerLevel: 1,
    ));
    $service->submitForReview($advertiser, $campaign);
    $service->approve($this->moderator(), $campaign);

    config(['campaigns.worker_levels' => [1 => ['approved' => 1, 'approval_rate' => 50]]]);

    $newcomer = $this->eligibleUser();
    $this->actingAs($newcomer)->get('/tasks')->assertInertia(fn ($page) => $page->has('tasks', 0));
    expect(listError(fn () => $this->submissionService()->submit($newcomer, $campaign, 'done', null)))
        ->toBe(CampaignErrorCode::WorkerLevelTooLow);

    $experienced = $this->eligibleUser();
    giveTrackRecord($this, $experienced, approved: 1);

    expect(listError(fn () => $this->submissionService()->submit($experienced, $campaign, 'done', null)))->toBeNull();
});

test('the workers page lists the advertiser’s own entries and they can remove them', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $worker = $this->eligibleUser();
    $worker->profile->forceFill(['username' => 'ramworks'])->save();
    $submission = $this->submissionService()->submit($worker, $campaign, 'done', null);
    $entry = app(WorkerListService::class)->addFromSubmission($advertiser, $submission, WorkerListType::Favourite);

    $this->actingAs($advertiser)->get('/advertise/workers')->assertInertia(fn ($page) => $page
        ->component('advertise/workers/index')
        ->has('entries', 1)
        ->where('entries.0.username', 'ramworks')
        ->where('entries.0.list', 'favourite')
        ->where('entries.0.stats.level', 0)
        ->missing('entries.0.email'));

    $this->actingAs($this->eligibleUser())->delete('/advertise/workers/'.$entry->id)->assertNotFound();
    $this->actingAs($advertiser)->delete('/advertise/workers/'.$entry->id)->assertRedirect();
    expect(AdvertiserWorkerListEntry::count())->toBe(0);
});

test('review cards show the worker’s level and list to the advertiser', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $worker = $this->eligibleUser();
    $submission = $this->submissionService()->submit($worker, $campaign, 'done', null);
    app(WorkerListService::class)->addFromSubmission($advertiser, $submission, WorkerListType::Favourite);

    $this->actingAs($advertiser)->get('/advertise/reviews')->assertInertia(fn ($page) => $page
        ->where('submissions.0.worker.stats.level', 0)
        ->where('submissions.0.worker.stats.approvalRate', null)
        ->where('submissions.0.worker.list', 'favourite')
        ->where('submissions.0.worker.email', null));

    $this->actingAs($worker)->get('/submissions')->assertInertia(fn ($page) => $page
        ->where('stats.level', 0)
        ->where('stats.pending', 1)
        ->where('stats.nextLevel.level', 1));
});

test('a draft can be limited to favourites and a level from the form', function () {
    $advertiser = $this->fundedAdvertiser();

    $this->actingAs($advertiser)->post('/advertise/campaigns', [
        'title' => 'Picky task',
        'instructions' => 'Do it.',
        'proof_instructions' => 'Send it.',
        'reward' => '0.20',
        'slots' => 3,
        'countries' => [],
        'worker_audience' => 'favourites',
        'min_worker_level' => 2,
    ])->assertRedirect();

    $campaign = Campaign::sole();
    expect($campaign->worker_audience)->toBe(WorkerAudience::Favourites);
    expect($campaign->min_worker_level)->toBe(2);

    $this->actingAs($advertiser)->post('/advertise/campaigns', [
        'title' => 'Bad level',
        'instructions' => 'Do it.',
        'proof_instructions' => 'Send it.',
        'reward' => '0.20',
        'slots' => 3,
        'min_worker_level' => 7,
    ])->assertSessionHasErrors('min_worker_level');
});

test('the task page shows how the advertiser has reviewed proof so far', function () {
    $advertiser = $this->fundedAdvertiser();
    $done = $this->activeCampaign($advertiser, '0.50', 5);
    $open = $this->activeCampaign($advertiser, '0.50', 5);

    foreach ([true, true, true, false] as $approve) {
        $s = $this->submissionService()->submit($this->eligibleUser(), $done, 'done', null);
        $approve ? $this->submissionService()->approve($advertiser, $s) : $this->submissionService()->reject($advertiser, $s, 'No');
    }

    $this->actingAs($this->eligibleUser())->get('/tasks/'.$open->id)->assertInertia(fn ($page) => $page
        ->where('advertiserRecord.approved', 3)
        ->where('advertiserRecord.rejected', 1)
        ->where('advertiserRecord.approvalRate', 75));
});
