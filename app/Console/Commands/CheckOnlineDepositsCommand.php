<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Wallet\Services\DepositService;
use Illuminate\Console\Command;

/**
 * Scheduled every five minutes (routes/console.php): asks eSewa and Khalti
 * about online deposits still waiting for payment, so a payment is
 * credited even when the advertiser closes the tab before coming back,
 * an abandoned one is marked failed, and one the gateway can't settle
 * reaches the staff queue. Every check is idempotent.
 */
final class CheckOnlineDepositsCommand extends Command
{
    protected $signature = 'deposits:check-online {--limit=100 : Most deposits to check in one run}';

    protected $description = 'Check online deposits that are waiting for payment with their gateway.';

    public function handle(DepositService $deposits): int
    {
        $checked = $deposits->checkDueOnline(max(1, (int) $this->option('limit')));

        $this->line("Online deposits checked: {$checked}");

        return self::SUCCESS;
    }
}
