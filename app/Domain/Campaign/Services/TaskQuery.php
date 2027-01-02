<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Services;

use App\Domain\Campaign\Enums\CampaignStatus;
use App\Domain\Campaign\Enums\WorkerAudience;
use App\Domain\Campaign\Enums\WorkerListType;
use App\Domain\Campaign\Models\AdvertiserWorkerListEntry;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The tasks a worker can do right now: active, started, not ended, with a
 * free slot, not their own campaign, targeted at their country (or at no
 * particular country), not already submitted by them, not from an
 * advertiser who blocked them, limited to favourites only if they are one,
 * at or below their worker level, and under its daily limit today. SubmissionService re-checks all of
 * this under the campaign lock when they submit.
 */
final class TaskQuery
{
    public function __construct(private readonly WorkerStats $stats) {}

    /**
     * @return Collection<int, Campaign>
     */
    public function availableFor(User $worker, int $limit = 50): Collection
    {
        return $this->availableQuery($worker)
            ->orderByDesc('reward_atomic')
            ->orderByDesc('activated_at')
            ->limit($limit)
            ->get();
    }

    public const array SORTS = ['reward', 'newest', 'ending'];

    /**
     * One page of open tasks, optionally filtered by words in the title
     * or steps, sorted by reward (default), newest or ending soonest.
     *
     * @return LengthAwarePaginator<int, Campaign>
     */
    public function pageFor(User $worker, ?string $search = null, string $sort = 'reward', int $perPage = 25): LengthAwarePaginator
    {
        $query = $this->availableQuery($worker);
        $search = $search !== null ? trim($search) : '';

        if ($search !== '') {
            $like = '%'.mb_substr($search, 0, 100).'%';
            $query->where(fn (Builder $q) => $q->where('title', 'like', $like)->orWhere('instructions', 'like', $like));
        }

        match ($sort) {
            'newest' => $query->orderByDesc('activated_at'),
            'ending' => $query->orderByRaw('case when ends_at is null then 1 else 0 end')->orderBy('ends_at'),
            default => $query->orderByDesc('reward_atomic')->orderByDesc('activated_at'),
        };

        return $query->orderBy('id')->paginate($perPage)->withQueryString();
    }

    public function isAvailableFor(User $worker, Campaign $campaign): bool
    {
        return $this->availableQuery($worker)->whereKey($campaign->id)->exists();
    }

    /**
     * @return Builder<Campaign>
     */
    private function availableQuery(User $worker): Builder
    {
        $now = Carbon::now();
        $country = $worker->profile?->country_code;
        $level = $this->stats->for($worker->id)->level;

        $listedBy = fn (WorkerListType $list) => AdvertiserWorkerListEntry::query()
            ->select('advertiser_id')
            ->where('worker_id', $worker->id)
            ->where('list', $list->value);

        return Campaign::query()
            ->where('status', CampaignStatus::Active->value)
            ->where('advertiser_id', '!=', $worker->id)
            ->whereColumn('slots_claimed', '<', 'slots')
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->where(function (Builder $q) use ($country): void {
                $q->whereDoesntHave('countries');

                if ($country !== null) {
                    $q->orWhereHas('countries', fn (Builder $c) => $c->where('code', strtoupper($country)));
                }
            })
            ->whereNotIn('id', CampaignSubmission::query()->select('campaign_id')->where('worker_id', $worker->id))
            ->whereNotIn('advertiser_id', $listedBy(WorkerListType::Blocked))
            ->where('min_worker_level', '<=', $level)
            ->where(fn (Builder $q) => $q
                ->whereNull('daily_limit')
                ->orWhere('daily_limit', '>', CampaignSubmission::query()
                    ->selectRaw('count(*)')
                    ->whereColumn('campaign_submissions.campaign_id', 'campaigns.id')
                    ->where('campaign_submissions.created_at', '>=', $now->copy()->startOfDay())))
            ->where(fn (Builder $q) => $q
                ->where('worker_audience', WorkerAudience::Everyone->value)
                ->orWhereIn('advertiser_id', $listedBy(WorkerListType::Favourite)));
    }
}
