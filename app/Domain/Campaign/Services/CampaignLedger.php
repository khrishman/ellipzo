<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Services;

use App\Domain\Campaign\Enums\CampaignErrorCode;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Campaign\Models\CampaignTopUp;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Data\PostLedgerEntryCommand;
use App\Domain\Wallet\Data\PostLedgerTransactionCommand;
use App\Domain\Wallet\Enums\LedgerEntryType;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Enums\RelatedEntityType;
use App\Domain\Wallet\Exceptions\InsufficientBalanceException;
use App\Domain\Wallet\Exceptions\LedgerInvariantViolationException;
use App\Domain\Wallet\Services\LedgerPostingEngine;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Every ledger movement campaigns make, all through
 * LedgerPostingEngine::post():
 *
 *   approve campaign   fund_reservation       advertiser advertising_available -> advertising_reserved (budget)
 *   add slots (live)   fund_reservation       advertiser advertising_available -> advertising_reserved (slots x cost per task)
 *   approve submission submission_settlement  advertiser advertising_reserved  -> worker earning_pending (worker amount)
 *                                                                               + platform platform_fee (fee, if any)
 *   hold period ends   earning_maturity       worker earning_pending           -> worker earning_available
 *   finish campaign    fund_release           advertiser advertising_reserved  -> advertising_available (unclaimed slots)
 *   reject after finish fund_release          advertiser advertising_reserved  -> advertising_available (that task's cost)
 *
 * The platform fee is charged only on approved tasks, in the same
 * transaction as the worker's credit, so the two can never drift apart.
 * Rewards on hold are worker money: the fee is never taken from
 * earning_pending.
 *
 * Each business reference is derived from the campaign or submission id,
 * so a step can never be posted twice. Callers must already hold the
 * campaign (and submission) row lock inside a database transaction; the
 * engine then locks the wallet accounts in its own canonical order.
 */
final class CampaignLedger
{
    public function __construct(
        private readonly LedgerPostingEngine $engine,
        private readonly WalletAccountProvisioner $provisioner,
    ) {}

    public function reserveBudget(Campaign $campaign, User $actor): void
    {
        $this->assertInTransaction();

        $advertiser = $this->provisioner->provisionUserAccountsWithinTransaction($this->advertiserOf($campaign));
        $budget = $campaign->budget();

        try {
            $this->post(
                LedgerTransactionType::FundReservation,
                'fund_reservation:campaign:'.$campaign->id,
                'Campaign budget reserved',
                $actor,
                RelatedEntityType::Campaign,
                $campaign->id,
                $advertiser->advertisingAvailable->id,
                $advertiser->advertisingReserved->id,
                $budget,
            );
        } catch (InsufficientBalanceException $exception) {
            throw CampaignException::because(CampaignErrorCode::InsufficientAdvertiserBalance, $exception);
        }
    }

    /**
     * Reserves the budget for slots added to a live campaign. One posting
     * per top-up row, so a retried request can't charge twice.
     */
    public function reserveTopUp(Campaign $campaign, CampaignTopUp $topUp, User $actor): void
    {
        $this->assertInTransaction();

        $advertiser = $this->provisioner->provisionUserAccountsWithinTransaction($this->advertiserOf($campaign));

        try {
            $this->post(
                LedgerTransactionType::FundReservation,
                'fund_reservation:campaign_top_up:'.$topUp->id,
                'Campaign slots added',
                $actor,
                RelatedEntityType::Campaign,
                $campaign->id,
                $advertiser->advertisingAvailable->id,
                $advertiser->advertisingReserved->id,
                $topUp->amount(),
            );
        } catch (InsufficientBalanceException $exception) {
            throw CampaignException::because(CampaignErrorCode::TopUpNotCovered, $exception);
        }
    }

    public function releaseUnusedBudget(Campaign $campaign, Money $amount, ?User $actor): void
    {
        $this->assertInTransaction();

        if (! $amount->isPositive()) {
            return;
        }

        $advertiser = $this->provisioner->provisionUserAccountsWithinTransaction($this->advertiserOf($campaign));

        $this->post(
            LedgerTransactionType::FundRelease,
            'fund_release:campaign:'.$campaign->id,
            'Unused campaign budget released',
            $actor,
            RelatedEntityType::Campaign,
            $campaign->id,
            $advertiser->advertisingReserved->id,
            $advertiser->advertisingAvailable->id,
            $amount,
        );
    }

    public function releaseRejectedReward(Campaign $campaign, CampaignSubmission $submission, ?User $actor): void
    {
        $this->assertInTransaction();

        $advertiser = $this->provisioner->provisionUserAccountsWithinTransaction($this->advertiserOf($campaign));

        $this->post(
            LedgerTransactionType::FundRelease,
            'fund_release:submission:'.$submission->id,
            'Rejected task reward released',
            $actor,
            RelatedEntityType::Submission,
            $submission->id,
            $advertiser->advertisingReserved->id,
            $advertiser->advertisingAvailable->id,
            $submission->cost(),
        );
    }

    public function settleSubmission(Campaign $campaign, CampaignSubmission $submission, ?User $actor): void
    {
        $this->assertInTransaction();

        $advertiser = $this->provisioner->provisionUserAccountsWithinTransaction($this->advertiserOf($campaign));
        $worker = $this->provisioner->provisionUserAccountsWithinTransaction($this->workerOf($submission));

        $credits = [
            new PostLedgerEntryCommand($worker->earningPending->id, LedgerEntryType::Credit, $submission->workerAmount()),
        ];

        if ($submission->platformFee()->isPositive()) {
            $credits[] = new PostLedgerEntryCommand($this->provisioner->platformFeeAccount()->id, LedgerEntryType::Credit, $submission->platformFee());
        }

        $this->engine->post(new PostLedgerTransactionCommand(
            type: LedgerTransactionType::SubmissionSettlement,
            businessReference: 'submission_settlement:submission:'.$submission->id,
            correlationId: (string) Str::uuid(),
            description: 'Task reward (on hold)',
            actor: $actor,
            relatedEntityType: RelatedEntityType::Submission,
            relatedEntityId: $submission->id,
            entries: [
                new PostLedgerEntryCommand($advertiser->advertisingReserved->id, LedgerEntryType::Debit, $submission->cost()),
                ...$credits,
            ],
        ));
    }

    public function matureSubmission(CampaignSubmission $submission): void
    {
        $this->assertInTransaction();

        $worker = $this->provisioner->provisionUserAccountsWithinTransaction($this->workerOf($submission));

        $this->post(
            LedgerTransactionType::EarningMaturity,
            'earning_maturity:submission:'.$submission->id,
            'Task reward available',
            null,
            RelatedEntityType::Submission,
            $submission->id,
            $worker->earningPending->id,
            $worker->earningAvailable->id,
            $submission->workerAmount(),
        );
    }

    private function post(
        LedgerTransactionType $type,
        string $businessReference,
        string $description,
        ?User $actor,
        RelatedEntityType $relatedType,
        string $relatedId,
        string $fromAccountId,
        string $toAccountId,
        Money $amount,
    ): void {
        $this->engine->post(new PostLedgerTransactionCommand(
            type: $type,
            businessReference: $businessReference,
            correlationId: (string) Str::uuid(),
            description: $description,
            actor: $actor,
            relatedEntityType: $relatedType,
            relatedEntityId: $relatedId,
            entries: [
                new PostLedgerEntryCommand($fromAccountId, LedgerEntryType::Debit, $amount),
                new PostLedgerEntryCommand($toAccountId, LedgerEntryType::Credit, $amount),
            ],
        ));
    }

    private function advertiserOf(Campaign $campaign): User
    {
        return User::query()->findOrFail($campaign->advertiser_id);
    }

    private function workerOf(CampaignSubmission $submission): User
    {
        return User::query()->findOrFail($submission->worker_id);
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LedgerInvariantViolationException('Campaign ledger postings must run inside the caller\'s database transaction.');
        }
    }
}
