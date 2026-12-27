<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services;

use App\Domain\Wallet\Data\DepositLimits;
use App\Domain\Wallet\Data\DepositMethod;
use App\Domain\Wallet\Enums\DepositStatus;
use App\Domain\Wallet\Models\DepositRequest;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Shapes deposit data for the advertiser's funds page and the staff
 * deposit queue. Only allowlisted fields leave here - never raw models,
 * and never the stored path of a proof screenshot.
 */
final class DepositPresenter
{
    public function __construct(
        private readonly DepositService $deposits,
        private readonly WalletAccountProvisioner $walletAccountProvisioner,
        private readonly LedgerBalanceReader $balanceReader,
        private readonly DepositMethodRegistry $depositMethods,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function presentForUser(User $user): array
    {
        $accounts = $this->walletAccountProvisioner->provisionUserAccounts($user);
        $problem = $this->deposits->eligibilityProblem($user);
        $limits = DepositLimits::fromConfig();
        $openCount = $this->deposits->openCountFor($user);
        $methods = $this->depositMethods->available();

        $history = DepositRequest::query()
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $blockedReason = $problem?->message();

        if ($blockedReason === null && $openCount >= $limits->maxOpenPerUser) {
            $blockedReason = 'You already have the most deposits waiting for review. Wait for one to be checked first.';
        }

        if ($blockedReason === null && $methods === []) {
            $blockedReason = 'Adding funds is not set up yet. Please check back soon.';
        }

        return [
            'balances' => [
                'available' => WithdrawalPresenter::money($this->balanceReader->currentBalance($accounts->advertisingAvailable)->balance),
                'reserved' => WithdrawalPresenter::money($this->balanceReader->currentBalance($accounts->advertisingReserved)->balance),
            ],
            'methods' => array_values(array_map(fn (DepositMethod $method): array => $method->toArray(), $methods)),
            'limits' => $limits->toArray(),
            'maxProofKilobytes' => max(1, (int) config('deposits.proof.max_kilobytes', 5120)),
            'canRequest' => $blockedReason === null,
            'blockedReason' => $blockedReason,
            'deposits' => $history->map(fn (DepositRequest $d): array => [
                ...$this->baseItem($d),
                'canCancel' => $d->status === DepositStatus::Pending,
            ])->all(),
        ];
    }

    /**
     * @param  Collection<int, DepositRequest>  $rows
     * @return list<array<string, mixed>>
     */
    public function presentQueue(Collection $rows, User $viewer): array
    {
        return $rows->map(function (DepositRequest $d) use ($viewer): array {
            return [
                ...$this->baseItem($d),
                'user' => [
                    'id' => $d->user?->id,
                    'name' => $d->user?->name,
                    'email' => $d->user?->email,
                ],
                'mode' => $d->deposit_mode->value,
                'hasProof' => $d->proof_path !== null,
                'proofUrl' => $d->proof_path !== null ? route('admin.deposits.proof', $d) : null,
                'claimedBy' => $d->claimer?->name,
                'claimedAt' => $d->claimed_at?->toIso8601String(),
                'claimExpired' => $d->status === DepositStatus::Processing && $this->deposits->claimHasExpired($d),
                'claimedByViewer' => $d->claimed_by === $viewer->id,
                'isViewersOwn' => $d->user_id === $viewer->id,
                'processedBy' => $d->processor?->name,
                'earlierRejections' => $d->status->isOpen() ? $this->deposits->earlierRejectionsFor($d) : 0,
                'rateSource' => $d->exchange_rate_source,
            ];
        })->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function baseItem(DepositRequest $d): array
    {
        $credited = $d->creditedAmount();

        return [
            'id' => $d->id,
            'methodLabel' => $this->depositMethods->find($d->deposit_method)?->label ?? $d->deposit_method,
            'amount' => MinorAmount::format($d->amount_minor),
            'currency' => $d->currency,
            'reference' => $d->external_reference,
            'status' => $d->status->value,
            'statusLabel' => $d->status->label(),
            'requestedAt' => $d->created_at?->toIso8601String(),
            'approvedAt' => $d->approved_at?->toIso8601String(),
            'receivedAmount' => $d->received_amount_minor !== null ? MinorAmount::format($d->received_amount_minor) : null,
            'exchangeRate' => $d->exchange_rate,
            'credited' => $credited !== null ? WithdrawalPresenter::money($credited) : null,
            'rejectionReason' => $d->rejection_reason,
        ];
    }
}
