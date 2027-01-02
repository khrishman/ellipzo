<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Services;

use App\Domain\Campaign\Enums\CampaignErrorCode;
use App\Domain\Campaign\Enums\WorkerAudience;
use App\Domain\Campaign\Enums\WorkerListType;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Campaign\Models\AdvertiserWorkerListEntry;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * An advertiser's blocked and favourite workers, and who may do a
 * campaign because of them.
 *
 * Advertisers only ever pick workers from submissions to their own
 * campaigns, so they can't look people up or add someone who has never
 * worked for them. A worker is on at most one of an advertiser's lists:
 * adding them to the other list moves them.
 *
 * Blocking only stops new work. Submissions a worker already sent are
 * reviewed as usual.
 */
final class WorkerListService
{
    public const int MAX_ENTRIES = 5000;

    public function __construct(private readonly WorkerStats $stats) {}

    public function addFromSubmission(User $advertiser, CampaignSubmission $submission, WorkerListType $list): AdvertiserWorkerListEntry
    {
        $campaign = Campaign::query()->whereKey($submission->campaign_id)->first();

        if ($campaign === null || $campaign->advertiser_id !== $advertiser->id || $submission->worker_id === $advertiser->id) {
            throw CampaignException::because(CampaignErrorCode::NotAllowed);
        }

        return $this->put($advertiser->id, $submission->worker_id, $list);
    }

    public function remove(User $advertiser, AdvertiserWorkerListEntry $entry): void
    {
        if ($entry->advertiser_id !== $advertiser->id) {
            throw CampaignException::because(CampaignErrorCode::NotAllowed);
        }

        $entry->delete();
    }

    public function listOf(int $advertiserId, int $workerId): ?WorkerListType
    {
        $value = AdvertiserWorkerListEntry::query()
            ->where('advertiser_id', $advertiserId)
            ->where('worker_id', $workerId)
            ->value('list');

        return match (true) {
            $value === null => null,
            $value instanceof WorkerListType => $value,
            default => WorkerListType::from((string) $value),
        };
    }

    /**
     * @param  list<int>  $workerIds
     * @return array<int, WorkerListType>
     */
    public function listsFor(int $advertiserId, array $workerIds): array
    {
        if ($workerIds === []) {
            return [];
        }

        return AdvertiserWorkerListEntry::query()
            ->where('advertiser_id', $advertiserId)
            ->whereIn('worker_id', array_values(array_unique($workerIds)))
            ->get(['worker_id', 'list'])
            ->mapWithKeys(fn (AdvertiserWorkerListEntry $e): array => [$e->worker_id => $e->list])
            ->all();
    }

    /**
     * Why $worker may not do $campaign because of the advertiser's lists
     * or the campaign's level, or null when they may. Countries, slots
     * and dates are checked elsewhere.
     */
    public function problemFor(Campaign $campaign, User $worker, ?int $workerLevel = null): ?CampaignErrorCode
    {
        $list = $this->listOf($campaign->advertiser_id, $worker->id);

        if ($list === WorkerListType::Blocked) {
            return CampaignErrorCode::WorkerNotAllowed;
        }

        if (($campaign->worker_audience ?? WorkerAudience::Everyone) === WorkerAudience::Favourites && $list !== WorkerListType::Favourite) {
            return CampaignErrorCode::WorkerNotAllowed;
        }

        if ($campaign->min_worker_level > 0) {
            $workerLevel ??= $this->stats->for($worker->id)->level;

            if ($workerLevel < $campaign->min_worker_level) {
                return CampaignErrorCode::WorkerLevelTooLow;
            }
        }

        return null;
    }

    private function put(int $advertiserId, int $workerId, WorkerListType $list): AdvertiserWorkerListEntry
    {
        try {
            return DB::transaction(function () use ($advertiserId, $workerId, $list): AdvertiserWorkerListEntry {
                $entry = AdvertiserWorkerListEntry::query()
                    ->where('advertiser_id', $advertiserId)
                    ->where('worker_id', $workerId)
                    ->lockForUpdate()
                    ->first();

                if ($entry === null) {
                    if (AdvertiserWorkerListEntry::query()->where('advertiser_id', $advertiserId)->count() >= self::MAX_ENTRIES) {
                        throw CampaignException::because(CampaignErrorCode::WorkerListFull);
                    }

                    $entry = new AdvertiserWorkerListEntry;
                    $entry->advertiser_id = $advertiserId;
                    $entry->worker_id = $workerId;
                }

                $entry->list = $list;
                $entry->save();

                return $entry;
            });
        } catch (UniqueConstraintViolationException) {
            // Two clicks at once: the other request added them first.
            return $this->put($advertiserId, $workerId, $list);
        }
    }
}
