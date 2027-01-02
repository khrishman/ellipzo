<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Risk\Models\RiskSignal;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Deletes recorded IP addresses, browsers and device hashes older than
 * config('risk.retention_days'). Flags (and their notes) are kept.
 * Scheduled daily in routes/console.php.
 */
final class PruneRiskSignalsCommand extends Command
{
    protected $signature = 'risk:prune-signals';

    protected $description = 'Delete fraud-check signals (IP, browser, device) older than the retention period.';

    public function handle(): int
    {
        $days = max(1, (int) config('risk.retention_days', 180));
        $cutoff = Carbon::now()->subDays($days);
        $deleted = 0;

        do {
            $ids = RiskSignal::query()->where('created_at', '<', $cutoff)->orderBy('id')->limit(1000)->pluck('id');
            $deleted += $ids->isEmpty() ? 0 : RiskSignal::query()->whereKey($ids)->delete();
        } while ($ids->count() === 1000);

        $this->info("Deleted {$deleted} signal(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
