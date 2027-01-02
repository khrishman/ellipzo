<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services;

use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Crypto\CryptoNetwork;
use App\Domain\Wallet\Data\DepositLimits;
use App\Domain\Wallet\Data\DepositMethod;
use App\Domain\Wallet\Enums\DepositStatus;
use App\Domain\Wallet\Models\DepositRequest;
use App\Domain\Wallet\Models\DepositReturn;
use App\Models\User;
use Illuminate\Support\Carbon;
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
        $methods = $this->depositMethods->available($user->profile?->country_code);

        $history = DepositRequest::query()
            ->with('returns')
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
            'methods' => array_values(array_map(fn (DepositMethod $method): array => [
                ...$method->toArray(),
                'online' => $this->depositMethods->acceptsOnline($method),
                'limits' => DepositLimits::forMethod($method)->toArray(),
            ], $methods)),
            'quotedRate' => $this->depositMethods->quotedRate(),
            'limits' => $limits->toArray(),
            'maxProofKilobytes' => max(1, (int) config('deposits.proof.max_kilobytes', 5120)),
            'canRequest' => $blockedReason === null,
            'blockedReason' => $blockedReason,
            'deposits' => $history->map(fn (DepositRequest $d): array => [
                ...$this->baseItem($d),
                'canCancel' => $d->status === DepositStatus::Pending && ! $d->isOnline(),
                'canCheck' => $d->isOnline() && in_array($d->status, [DepositStatus::AwaitingPayment, DepositStatus::Failed], true),
                'payUrl' => $this->canContinuePaying($d) ? route('advertise.funds.pay', $d) : null,
                'payTo' => $this->payTo($d),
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
                'gatewayStatus' => $d->gateway_status,
                'gatewayCheckedAt' => $d->gateway_checked_at?->toIso8601String(),
                'gatewayTransactionId' => $d->gateway_transaction_id,
                'referenceUrl' => $this->explorerUrl($d, $d->isOnline() ? $d->gateway_transaction_id : $d->external_reference),
                'usdPegged' => $this->depositMethods->find($d->deposit_method)?->usdPegged ?? false,
                'receivingAccount' => $this->depositMethods->find($d->deposit_method)?->account,
                'reviewReason' => $d->review_reason,
                'canCheckReturns' => $d->isOnline() && $d->status === DepositStatus::Approved
                    && ($this->depositMethods->find($d->deposit_method)?->card ?? false),
                'canCheck' => $d->isOnline() && in_array($d->status, [
                    DepositStatus::AwaitingPayment,
                    DepositStatus::Failed,
                    DepositStatus::Pending,
                    DepositStatus::Processing,
                ], true),
            ];
        })->all();
    }

    public function methodLabel(DepositRequest $d): string
    {
        return $this->depositMethods->find($d->deposit_method)?->label ?? $d->deposit_method;
    }

    /**
     * @return array<string, mixed>
     */
    private function baseItem(DepositRequest $d): array
    {
        $credited = $d->creditedAmount();

        return [
            'id' => $d->id,
            'methodLabel' => $this->methodLabel($d),
            'online' => $d->isOnline(),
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
            'quotedRate' => $d->quoted_rate,
            'paymentExpiresAt' => $d->payment_expires_at?->toIso8601String(),
            'networkLabel' => CryptoNetwork::tryFrom((string) $d->network)?->label(),
            'usdPegged' => $this->depositMethods->find($d->deposit_method)?->usdPegged ?? false,
            'returns' => $d->returns->map(fn (DepositReturn $r): array => [
                'id' => $r->id,
                'kind' => $r->kind->value,
                'kindLabel' => $r->kind->label(),
                'amount' => WithdrawalPresenter::money($r->amount()),
                'collected' => WithdrawalPresenter::money($r->collected()),
                'owed' => WithdrawalPresenter::money(Money::fromAtomic($r->owedAtomic(), Currency::USD)),
                'status' => $r->status->value,
                'statusLabel' => $r->status->label(),
            ])->values()->all(),
        ];
    }

    /**
     * The address and exact coin amount NOWPayments asked for, while the
     * payment is still open.
     *
     * @return array{address: string, amount: string, currency: string}|null
     */
    private function payTo(DepositRequest $d): ?array
    {
        if (! $d->isOnline()
            || $d->status !== DepositStatus::AwaitingPayment
            || $d->gateway_pay_address === null
            || $d->gateway_pay_amount === null
            || ($d->payment_expires_at !== null && $d->payment_expires_at->lte(Carbon::now()))
        ) {
            return null;
        }

        return [
            'address' => $d->gateway_pay_address,
            'amount' => $d->gateway_pay_amount,
            'currency' => $d->currency,
        ];
    }

    private function explorerUrl(DepositRequest $d, ?string $hash): ?string
    {
        $network = CryptoNetwork::tryFrom((string) $d->network);

        return $network !== null && $hash !== null ? $network->explorerTransactionUrl($hash) : null;
    }

    /**
     * eSewa is paid through a form our own page posts, so an advertiser
     * who left that page can open it again while the payment window is
     * open. Khalti's page is opened once (it has a session id).
     */
    private function canContinuePaying(DepositRequest $d): bool
    {
        return $d->isOnline()
            && $d->status === DepositStatus::AwaitingPayment
            && $d->gateway_token === null
            && $d->payment_expires_at !== null
            && $d->payment_expires_at->gt(Carbon::now());
    }
}
