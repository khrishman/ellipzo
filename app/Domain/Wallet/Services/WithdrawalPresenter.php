<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services;

use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Crypto\CryptoNetwork;
use App\Domain\Wallet\Data\WithdrawalLimits;
use App\Domain\Wallet\Enums\WithdrawalStatus;
use App\Domain\Wallet\Models\WithdrawalRequest;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Shapes withdrawal data for the user's withdrawals page and the staff
 * payout queue. Only allowlisted fields leave here - never raw models.
 */
final class WithdrawalPresenter
{
    public function __construct(
        private readonly WithdrawalService $withdrawals,
        private readonly WalletAccountProvisioner $walletAccountProvisioner,
        private readonly LedgerBalanceReader $balanceReader,
        private readonly PayoutMethodRegistry $payoutMethods,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function presentForUser(User $user): array
    {
        $accounts = $this->walletAccountProvisioner->provisionUserAccounts($user);
        $problem = $this->withdrawals->eligibilityProblem($user);
        $open = $this->withdrawals->openRequestFor($user);

        $history = WithdrawalRequest::query()
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        return [
            'balances' => [
                'available' => self::money($this->balanceReader->currentBalance($accounts->earningAvailable)->balance),
                'locked' => self::money($this->balanceReader->currentBalance($accounts->earningHeld)->balance),
                'paid' => self::money($this->withdrawals->paidTotalFor($user)),
            ],
            'methods' => array_values(array_map(fn ($method) => $method->toArray(), $this->payoutMethods->availableIn($user->profile?->country_code))),
            'limits' => WithdrawalLimits::fromConfig()->toArray(),
            'canRequest' => $problem === null && $open === null,
            'blockedReason' => $problem?->message() ?? ($open !== null ? 'You already have a withdrawal in progress.' : null),
            'withdrawals' => $history->map(fn (WithdrawalRequest $w): array => $this->userItem($w))->all(),
        ];
    }

    /**
     * @param  Collection<int, WithdrawalRequest>  $rows
     * @return list<array<string, mixed>>
     */
    public function presentQueue(Collection $rows, User $viewer): array
    {
        $providers = app(ProviderPayoutService::class);

        return $rows->map(function (WithdrawalRequest $w) use ($viewer, $providers): array {
            return [
                ...$this->baseItem($w),
                'user' => [
                    'id' => $w->user?->id,
                    'name' => $w->user?->name,
                    'email' => $w->user?->email,
                ],
                'payoutMode' => $w->payout_mode->value,
                'payoutCurrency' => $this->payoutMethods->find($w->payout_method)?->payoutCurrency,
                'payoutDecimals' => $this->payoutMethods->find($w->payout_method)?->payoutDecimals ?? 2,
                'referenceUrl' => $this->explorerUrl($w),
                'claimedBy' => $w->claimer?->name,
                'claimedAt' => $w->claimed_at?->toIso8601String(),
                'claimExpired' => $w->status === WithdrawalStatus::Processing && $this->withdrawals->claimHasExpired($w),
                'claimedByViewer' => $w->claimed_by === $viewer->id,
                'isViewersOwn' => $w->user_id === $viewer->id,
                'processedBy' => $w->processor?->name,
                'reviewReason' => $w->review_reason,
                'heldForReview' => $w->isHeldForReview(),
                'reviewClearedBy' => $w->review_cleared_at !== null ? $w->reviewClearer?->name : null,
                'payoutAmount' => $w->payout_amount_minor !== null
                    ? WithdrawalService::formatPayoutMinor($w->payout_amount_minor, $w->payout_decimals ?? 2).' '.$w->payout_currency
                    : null,
                'provider' => $w->provider,
                'providerBatchId' => $w->provider_batch_id,
                'providerStatus' => $w->provider_status,
                'providerError' => $w->provider_error,
                'providerConfirmed' => $w->provider_verified_at !== null,
                'providerSentAt' => $w->provider_sent_at?->toIso8601String(),
                'providerCheckedAt' => $w->provider_checked_at?->toIso8601String(),
                'canSendToProvider' => $viewer->can(WithdrawalService::PERMISSION_PROCESS) && $providers->canSend($w, $viewer),
                'canMoveToManual' => $viewer->can(WithdrawalService::PERMISSION_PROCESS) && $w->user_id !== $viewer->id && $providers->canMoveToManual($w),
            ];
        })->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function userItem(WithdrawalRequest $w): array
    {
        return [
            ...$this->baseItem($w),
            'canCancel' => $w->status === WithdrawalStatus::Pending,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function baseItem(WithdrawalRequest $w): array
    {
        return [
            'id' => $w->id,
            'methodLabel' => $this->payoutMethods->find($w->payout_method)?->label ?? $w->payout_method,
            'destination' => $w->destination,
            'amount' => self::money($w->amount()),
            'fee' => self::money($w->fee()),
            'amountToSend' => self::money($w->amountToSend()),
            'networkLabel' => CryptoNetwork::tryFrom((string) $w->payout_network)?->label(),
            'status' => $w->status->value,
            'statusLabel' => $w->status->label(),
            'requestedAt' => $w->created_at?->toIso8601String(),
            'paidAt' => $w->paid_at?->toIso8601String(),
            'reference' => $w->external_reference,
            'rejectionReason' => $w->rejection_reason,
        ];
    }

    private function explorerUrl(WithdrawalRequest $w): ?string
    {
        $network = CryptoNetwork::tryFrom((string) $w->payout_network);

        return $network !== null && $w->external_reference !== null ? $network->explorerTransactionUrl($w->external_reference) : null;
    }

    /**
     * Shows at least two decimals, and more only when the ledger amount
     * really has them (earnings can carry sub-cent precision).
     *
     * @return array{atomic: string, formatted: string, currency: string}
     */
    public static function money(Money $money): array
    {
        $decimal = $money->toDecimalString();
        [$whole, $fraction] = explode('.', $decimal);
        $fraction = rtrim($fraction, '0');
        $fraction = str_pad($fraction, 2, '0');

        return [
            'atomic' => $money->atomicString(),
            'formatted' => $whole.'.'.$fraction,
            'currency' => $money->currency()->value,
        ];
    }
}
