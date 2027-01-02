<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Data;

/**
 * A worker's counts, approval rate and level (see WorkerStats).
 */
final readonly class WorkerStatsData
{
    /**
     * @param  int|null  $approvalRateBps  approved / reviewed in basis points, null before the first review
     * @param  array{level: int, approved: int, approvalRate: int}|null  $nextLevel  what the next level needs
     */
    public function __construct(
        public int $approved,
        public int $rejected,
        public int $pending,
        public ?int $approvalRateBps,
        public int $level,
        public ?array $nextLevel,
    ) {}

    /** The approval rate as a whole percent, rounded down, or null. */
    public function approvalRatePercent(): ?int
    {
        return $this->approvalRateBps === null ? null : intdiv($this->approvalRateBps, 100);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'approved' => $this->approved,
            'rejected' => $this->rejected,
            'pending' => $this->pending,
            'approvalRate' => $this->approvalRatePercent(),
            'level' => $this->level,
            'nextLevel' => $this->nextLevel,
        ];
    }
}
