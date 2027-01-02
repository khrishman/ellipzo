<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Offerwall\Services\OfferwallService;
use Illuminate\Console\Command;

/**
 * Scheduled every fifteen minutes (routes/console.php): releases offer
 * rewards whose hold has ended to the worker's available balance.
 */
final class MatureOfferwallRewardsCommand extends Command
{
    protected $signature = 'offerwalls:mature';

    protected $description = 'Release offerwall rewards whose hold period has ended.';

    public function handle(OfferwallService $offerwalls): int
    {
        $this->line('Offer rewards released: '.$offerwalls->matureDue());

        return self::SUCCESS;
    }
}
