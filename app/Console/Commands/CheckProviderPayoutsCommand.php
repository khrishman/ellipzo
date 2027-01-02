<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Wallet\Services\ProviderPayoutService;
use Illuminate\Console\Command;

/**
 * Scheduled every five minutes (routes/console.php): asks the payout
 * provider about batches it is sending, marks finished payouts paid, and
 * gives back requests whose batch was never confirmed. Idempotent.
 */
final class CheckProviderPayoutsCommand extends Command
{
    protected $signature = 'payouts:check-provider';

    protected $description = 'Check payouts sent through a payout provider.';

    public function handle(ProviderPayoutService $payouts): int
    {
        $result = $payouts->syncDue();

        $this->line("Provider batches checked: {$result['batches']}, requests returned to staff: {$result['returned']}");

        return self::SUCCESS;
    }
}
