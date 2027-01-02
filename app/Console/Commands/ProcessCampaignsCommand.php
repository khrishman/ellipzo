<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Campaign\Services\CampaignService;
use App\Domain\Campaign\Services\SubmissionService;
use Illuminate\Console\Command;

/**
 * Scheduled every 15 minutes (routes/console.php): approves and pays
 * proofs whose review deadline has passed, rejects proofs that were sent
 * back for changes and not resubmitted in time, finishes campaigns whose
 * end date has passed (releasing unclaimed budget) and moves task
 * rewards whose hold period has ended into earning_available. Every step
 * is idempotent, so overlapping or repeated runs are harmless.
 */
final class ProcessCampaignsCommand extends Command
{
    protected $signature = 'campaigns:process';

    protected $description = 'Auto-approve overdue proofs, expire missed revisions, finish ended campaigns and release task rewards whose hold period is over.';

    public function handle(CampaignService $campaigns, SubmissionService $submissions): int
    {
        $autoApproved = $submissions->approveOverdue();
        $expired = $submissions->expireRevisions();
        $finished = $campaigns->finishEnded();
        $matured = $submissions->matureDue();

        $this->line("Proofs approved after the review deadline: {$autoApproved}");
        $this->line("Revisions not sent in time: {$expired}");
        $this->line("Campaigns finished: {$finished}");
        $this->line("Rewards released: {$matured}");

        return self::SUCCESS;
    }
}
