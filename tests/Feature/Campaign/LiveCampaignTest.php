<?php

use App\Domain\Campaign\Data\LiveCampaignChanges;
use App\Domain\Campaign\Enums\CampaignErrorCode;
use App\Domain\Campaign\Enums\CampaignStatus;
use App\Domain\Campaign\Enums\WorkerAudience;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignTopUp;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\LedgerTransaction;
use Illuminate\Support\Carbon;

function liveError(callable $action): ?CampaignErrorCode
{
    try {
        $action();
    } catch (CampaignException $exception) {
        return $exception->reason;
    }

    return null;
}

function liveChanges(Campaign $campaign, int $addSlots = 0, ?Carbon $endsAt = null, ?array $countries = null, WorkerAudience $audience = WorkerAudience::Everyone, int $level = 0): LiveCampaignChanges
{
    return new LiveCampaignChanges(
        addSlots: $addSlots,
        endsAt: $endsAt,
        countryCodes: $countries ?? $campaign->countries()->pluck('code')->all(),
        workerAudience: $audience,
        minWorkerLevel: $level,
    );
}

test('adding slots to a live campaign reserves their cost with the campaign’s own fee', function () {
    config(['campaigns.platform_fee_percent' => '10']);
    $advertiser = $this->fundedAdvertiser(20_000_000);
    $campaign = $this->activeCampaign($advertiser, '1.00', 5); // 5 x 1.10 = 5.50 reserved

    // A later fee change doesn't touch a live campaign's price per slot.
    config(['campaigns.platform_fee_percent' => '20']);

    $this->campaignService()->changeLive($advertiser, $campaign, liveChanges($campaign, addSlots: 3));

    $fresh = $campaign->fresh();
    expect($fresh->slots)->toBe(8);
    expect($fresh->budget_atomic)->toBe(8_800_000);
    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(8_800_000);
    expect($this->balanceOf($advertiser, 'advertising_available'))->toBe(11_200_000);

    $topUp = CampaignTopUp::sole();
    expect($topUp->slots_added)->toBe(3);
    expect($topUp->cost_per_task_atomic)->toBe(1_100_000);
    expect($topUp->amount_atomic)->toBe(3_300_000);

    $posting = LedgerTransaction::query()->where('business_reference', 'fund_reservation:campaign_top_up:'.$topUp->id)->sole();
    expect($posting->type)->toBe(LedgerTransactionType::FundReservation);
});

test('finishing a topped-up campaign releases every unclaimed slot, added ones included', function () {
    config(['campaigns.platform_fee_percent' => '0']);
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $campaign = $this->activeCampaign($advertiser, '1.00', 2);
    $service = $this->campaignService();

    $service->changeLive($advertiser, $campaign, liveChanges($campaign, addSlots: 2));

    $worker = $this->eligibleUser();
    $submission = $this->submissionService()->submit($worker, $campaign, 'done', null);
    $this->submissionService()->approve($advertiser, $submission);

    $service->finish($advertiser, $campaign);

    expect($this->balanceOf($advertiser, 'advertising_reserved'))->toBe(0);
    expect($this->balanceOf($advertiser, 'advertising_available'))->toBe(9_000_000);
    expect($this->balanceOf($worker, 'earning_pending'))->toBe(1_000_000);
});

test('a top-up the balance can’t cover changes nothing', function () {
    config(['campaigns.platform_fee_percent' => '0']);
    $advertiser = $this->fundedAdvertiser(5_000_000);
    $campaign = $this->activeCampaign($advertiser, '1.00', 4);

    expect(liveError(fn () => $this->campaignService()->changeLive($advertiser, $campaign, liveChanges($campaign, addSlots: 2, endsAt: now()->addWeek()))))
        ->toBe(CampaignErrorCode::TopUpNotCovered);

    $fresh = $campaign->fresh();
    expect($fresh->slots)->toBe(4);
    expect($fresh->ends_at)->toBeNull();
    expect(CampaignTopUp::count())->toBe(0);
    expect($this->balanceOf($advertiser, 'advertising_available'))->toBe(1_000_000);
});

test('only the owner can change a campaign, and only while it is running or paused', function () {
    config(['campaigns.platform_fee_percent' => '0']);
    $advertiser = $this->fundedAdvertiser();
    $service = $this->campaignService();
    $campaign = $this->activeCampaign($advertiser);
    $draft = $service->create($advertiser, $this->campaignInput());

    expect(liveError(fn () => $service->changeLive($this->eligibleUser(), $campaign, liveChanges($campaign, addSlots: 1))))->toBe(CampaignErrorCode::NotAllowed);
    expect(liveError(fn () => $service->changeLive($advertiser, $draft, liveChanges($draft, addSlots: 1))))->toBe(CampaignErrorCode::NotLive);

    $service->pause($advertiser, $campaign);
    expect(liveError(fn () => $service->changeLive($advertiser, $campaign, liveChanges($campaign, addSlots: 1))))->toBeNull();

    $service->finish($advertiser, $campaign);
    expect(liveError(fn () => $service->changeLive($advertiser, $campaign, liveChanges($campaign, addSlots: 1))))->toBe(CampaignErrorCode::NotLive);
});

test('slot counts, end dates, countries and levels are checked on live changes', function () {
    config(['campaigns.platform_fee_percent' => '0', 'campaigns.max_slots' => 12, 'campaigns.max_top_up_slots' => 5]);
    $advertiser = $this->fundedAdvertiser();
    $this->openCountry('PK', earning: false);
    $campaign = $this->activeCampaign($advertiser, '0.50', 10);
    $service = $this->campaignService();

    expect(liveError(fn () => $service->changeLive($advertiser, $campaign, liveChanges($campaign, addSlots: 6))))->toBe(CampaignErrorCode::InvalidTopUp);
    expect(liveError(fn () => $service->changeLive($advertiser, $campaign, liveChanges($campaign, addSlots: 3))))->toBe(CampaignErrorCode::InvalidTopUp);
    expect(liveError(fn () => $service->changeLive($advertiser, $campaign, liveChanges($campaign, addSlots: -1))))->toBe(CampaignErrorCode::InvalidTopUp);
    expect(liveError(fn () => $service->changeLive($advertiser, $campaign, liveChanges($campaign, endsAt: now()->subHour()))))->toBe(CampaignErrorCode::InvalidSchedule);
    expect(liveError(fn () => $service->changeLive($advertiser, $campaign, liveChanges($campaign, countries: ['PK']))))->toBe(CampaignErrorCode::InvalidCountry);
    expect(liveError(fn () => $service->changeLive($advertiser, $campaign, liveChanges($campaign, level: 9))))->toBe(CampaignErrorCode::InvalidWorkerLevel);

    $service->changeLive($advertiser, $campaign, liveChanges($campaign, addSlots: 2, endsAt: now()->addDays(3), countries: ['NP'], audience: WorkerAudience::Favourites, level: 2));

    $fresh = $campaign->fresh();
    expect($fresh->slots)->toBe(12);
    expect($fresh->ends_at->isFuture())->toBeTrue();
    expect($fresh->countries()->pluck('code')->all())->toBe(['NP']);
    expect($fresh->worker_audience)->toBe(WorkerAudience::Favourites);
    expect($fresh->min_worker_level)->toBe(2);
});

test('a campaign can be copied into a new draft with the same task', function () {
    config(['campaigns.platform_fee_percent' => '0']);
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser, '0.40', 7, ['NP']);
    $this->campaignService()->finish($advertiser, $campaign);

    $copy = $this->campaignService()->duplicate($advertiser, $campaign->fresh());

    expect($copy->id)->not->toBe($campaign->id);
    expect($copy->status)->toBe(CampaignStatus::Draft);
    expect($copy->title)->toBe($campaign->title);
    expect($copy->reward_atomic)->toBe(400_000);
    expect($copy->slots)->toBe(7);
    expect($copy->countries()->pluck('code')->all())->toBe(['NP']);

    expect(liveError(fn () => $this->campaignService()->duplicate($this->eligibleUser(), $campaign)))->toBe(CampaignErrorCode::NotAllowed);
});

test('the change page and form work end to end for the owner only', function () {
    config(['campaigns.platform_fee_percent' => '0']);
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $campaign = $this->activeCampaign($advertiser, '1.00', 2);

    $this->actingAs($this->eligibleUser())->get('/advertise/campaigns/'.$campaign->id.'/change')->assertNotFound();

    $this->actingAs($advertiser)->get('/advertise/campaigns/'.$campaign->id)
        ->assertInertia(fn ($page) => $page->where('actions.canChangeLive', true)->where('actions.canDuplicate', true));

    $this->actingAs($advertiser)->get('/advertise/campaigns/'.$campaign->id.'/change')
        ->assertInertia(fn ($page) => $page
            ->component('advertise/campaigns/live')
            ->where('values.add_slots', '0')
            ->where('balances.available.formatted', '8.00')
            ->has('limits.levels', 3));

    $this->actingAs($advertiser)->patch('/advertise/campaigns/'.$campaign->id.'/live', [
        'add_slots' => 3,
        'ends_at' => now()->addWeek()->toIso8601String(),
        'countries' => [],
        'worker_audience' => 'everyone',
        'min_worker_level' => 1,
    ])->assertRedirect('/advertise/campaigns/'.$campaign->id);

    expect($campaign->fresh()->slots)->toBe(5);
    expect($campaign->fresh()->min_worker_level)->toBe(1);

    $this->actingAs($advertiser)->get('/advertise/campaigns/'.$campaign->id)
        ->assertInertia(fn ($page) => $page->has('campaign.topUps', 1)->where('campaign.topUps.0.slotsAdded', 3));

    $this->actingAs($advertiser)->patch('/advertise/campaigns/'.$campaign->id.'/live', [
        'add_slots' => 100,
        'countries' => [],
        'worker_audience' => 'everyone',
        'min_worker_level' => 0,
    ])->assertSessionHasErrors(['campaign' => CampaignErrorCode::TopUpNotCovered->message()]);

    $this->actingAs($advertiser)->post('/advertise/campaigns/'.$campaign->id.'/duplicate')
        ->assertRedirect();
    expect(Campaign::query()->where('advertiser_id', $advertiser->id)->count())->toBe(2);
});

test('the owner downloads a campaign’s submissions as CSV', function () {
    config(['campaigns.platform_fee_percent' => '0']);
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $worker = $this->eligibleUser();
    $worker->profile->forceFill(['username' => 'sita'])->save();
    $this->submissionService()->submit($worker, $campaign, '=cmd|done', null);

    $this->actingAs($this->eligibleUser())->get('/advertise/campaigns/'.$campaign->id.'/submissions.csv')->assertNotFound();

    $csv = $this->actingAs($advertiser)->get('/advertise/campaigns/'.$campaign->id.'/submissions.csv')->streamedContent();

    expect($csv)->toStartWith('submission_id,worker,status');
    expect($csv)->toContain('sita,pending,0.5');
    expect($csv)->toContain("'=cmd|done");
    expect($csv)->not->toContain($worker->email);
});
