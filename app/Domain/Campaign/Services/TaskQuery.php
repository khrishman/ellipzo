<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Services;

use App\Domain\Campaign\Enums\CampaignStatus;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The tasks a worker can do right now: active, started, not ended, with a
 * free slot, not their own campaign, targeted at their country (or at no
 * particular country), and not already submitted by them. SubmissionService
 * re-checks all of this under the campaign lock when they submit.
 */
final class TaskQuery
{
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
            ->whereNotIn('id', CampaignSubmission::query()->select('campaign_id')->where('worker_id', $worker->id));
    }
}
