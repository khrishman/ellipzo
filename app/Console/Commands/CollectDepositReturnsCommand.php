<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Wallet\Services\DepositReturnService;
use Illuminate\Console\Command;

/**
 * Scheduled hourly (routes/console.php): asks the card provider again
 * about refunds and chargebacks on recent card deposits, in case a webhook
 * never arrived, and takes money still owed from advertising balances that
 * have money again. Every step is idempotent.
 */
final class CollectDepositReturnsCommand extends Command
{
    protected $signature = 'deposits:collect-returns {--limit=500 : Most deposits to check in one run}';

    protected $description = 'Check card deposits for refunds and chargebacks, and collect money still owed.';

    public function handle(DepositReturnService $returns): int
    {
        $result = $returns->runScheduled(max(1, (int) $this->option('limit')));

        $this->line("Card deposits checked: {$result['checked']}, could not check: {$result['failed']}, returns collected: {$result['collected']}");

        return self::SUCCESS;
    }
}
