<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Services;

use App\Domain\Campaign\Data\WorkerStatsData;
use App\Domain\Campaign\Enums\SubmissionStatus;
use App\Domain\Campaign\Models\CampaignSubmission;

/**
 * A worker's track record on Ellipzo and the level it earns them.
 *
 * Levels come from config/campaigns.php (worker_levels): each level needs
 * a number of approved tasks and an approval rate, where the rate is
 * approved / (approved + rejected). Submissions still waiting for review
 * don't count either way. Level 0 is every worker's starting level.
 *
 * Nothing is stored: stats are counted from campaign_submissions (indexed
 * on worker_id), so they can't drift from what actually happened.
 */
final class WorkerStats
{
    public function for(int $workerId): WorkerStatsData
    {
        return $this->forMany([$workerId])[$workerId];
    }

    /**
     * @param  list<int>  $workerIds
     * @return array<int, WorkerStatsData>
     */
    public function forMany(array $workerIds): array
    {
        $workerIds = array_values(array_unique($workerIds));

        /** @var array<int, array<string, int>> $counts */
        $counts = [];

        if ($workerIds !== []) {
            $rows = CampaignSubmission::query()
                ->whereIn('worker_id', $workerIds)
                ->selectRaw('worker_id, status, count(*) as total')
                ->groupBy('worker_id', 'status')
                ->toBase()
                ->get();

            foreach ($rows as $row) {
                $counts[(int) $row->worker_id][(string) $row->status] = (int) $row->total;
            }
        }

        $stats = [];

        foreach ($workerIds as $id) {
            $stats[$id] = $this->build(
                $counts[$id][SubmissionStatus::Approved->value] ?? 0,
                $counts[$id][SubmissionStatus::Rejected->value] ?? 0,
                $counts[$id][SubmissionStatus::Pending->value] ?? 0,
            );
        }

        return $stats;
    }

    public function build(int $approved, int $rejected, int $pending = 0): WorkerStatsData
    {
        $reviewed = $approved + $rejected;
        $rateBps = $reviewed > 0 ? intdiv($approved * 10_000, $reviewed) : null;

        $level = 0;
        $next = null;

        foreach (self::levels() as $number => $rule) {
            if ($approved >= $rule['approved'] && ($rateBps ?? 0) >= $rule['approval_rate'] * 100) {
                $level = $number;

                continue;
            }

            $next = [
                'level' => $number,
                'approved' => $rule['approved'],
                'approvalRate' => $rule['approval_rate'],
            ];

            break;
        }

        return new WorkerStatsData($approved, $rejected, $pending, $rateBps, $level, $next);
    }

    /**
     * How an advertiser reviews proof across all their campaigns:
     * [approved, rejected, approval rate in whole percent or null].
     *
     * @return array{approved: int, rejected: int, approvalRate: int|null}
     */
    public function advertiserReviewRecord(int $advertiserId): array
    {
        $counts = CampaignSubmission::query()
            ->join('campaigns', 'campaigns.id', '=', 'campaign_submissions.campaign_id')
            ->where('campaigns.advertiser_id', $advertiserId)
            ->whereIn('campaign_submissions.status', [SubmissionStatus::Approved->value, SubmissionStatus::Rejected->value])
            ->selectRaw('campaign_submissions.status as status, count(*) as total')
            ->groupBy('campaign_submissions.status')
            ->toBase()
            ->pluck('total', 'status');

        $approved = (int) ($counts[SubmissionStatus::Approved->value] ?? 0);
        $rejected = (int) ($counts[SubmissionStatus::Rejected->value] ?? 0);
        $reviewed = $approved + $rejected;

        return [
            'approved' => $approved,
            'rejected' => $rejected,
            'approvalRate' => $reviewed > 0 ? intdiv($approved * 100, $reviewed) : null,
        ];
    }

    public static function maxLevel(): int
    {
        $levels = self::levels();

        return $levels === [] ? 0 : (int) max(array_keys($levels));
    }

    /**
     * Level rules keyed by level number, lowest first.
     *
     * @return array<int, array{approved: int, approval_rate: int}>
     */
    public static function levels(): array
    {
        $levels = [];

        foreach ((array) config('campaigns.worker_levels', []) as $number => $rule) {
            $levels[(int) $number] = [
                'approved' => max(0, (int) ($rule['approved'] ?? 0)),
                'approval_rate' => min(100, max(0, (int) ($rule['approval_rate'] ?? 0))),
            ];
        }

        ksort($levels);

        return array_filter($levels, fn (int $number): bool => $number >= 1, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Rules as shown to people: "Level 2: 50 approved tasks, 90% approved".
     *
     * @return list<array{level: int, approved: int, approvalRate: int}>
     */
    public static function levelOptions(): array
    {
        $options = [];

        foreach (self::levels() as $number => $rule) {
            $options[] = ['level' => $number, 'approved' => $rule['approved'], 'approvalRate' => $rule['approval_rate']];
        }

        return $options;
    }
}
