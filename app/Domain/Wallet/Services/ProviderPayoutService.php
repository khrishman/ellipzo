<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services;

use App\Domain\Wallet\Contracts\PayoutProvider;
use App\Domain\Wallet\Data\PayoutMethod;
use App\Domain\Wallet\Data\ProviderPayoutItem;
use App\Domain\Wallet\Data\ProviderPayoutLine;
use App\Domain\Wallet\Enums\WithdrawalErrorCode;
use App\Domain\Wallet\Enums\WithdrawalStatus;
use App\Domain\Wallet\Exceptions\GatewayException;
use App\Domain\Wallet\Exceptions\ProviderPayoutUncertainException;
use App\Domain\Wallet\Exceptions\WithdrawalException;
use App\Domain\Wallet\Gateways\NowPaymentsPayoutProvider;
use App\Domain\Wallet\Models\WithdrawalRequest;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sends crypto withdrawals through a payout provider (NOWPayments) instead
 * of by hand, still through the same payout queue, holds and ledger.
 *
 *   send()    staff pick waiting requests -> they are claimed by that staff
 *             member and created as one provider batch. Nothing leaves yet.
 *   verify()  staff type the batch's 2FA code -> the provider sends.
 *   sync()    the provider reports each payout: finished (with a hash) is
 *             marked paid through WithdrawalService::markPaidFromProvider
 *             (withdrawal_settlement, exactly as a manual payment);
 *             rejected, or a batch nobody confirmed in time, comes back to
 *             the staff member to pay by hand; failed waits for staff to
 *             check with the provider.
 *   moveToManual()  staff take a request back from the provider once it
 *             can no longer send it, and pay it by hand.
 *
 * A request with the provider can't be paid by hand, rejected or taken
 * over until it comes back, so it can never be paid twice. Held requests
 * are never sent.
 */
final class ProviderPayoutService
{
    /** @var array<string, class-string<PayoutProvider>> */
    public const array PROVIDERS = [
        'nowpayments' => NowPaymentsPayoutProvider::class,
    ];

    /** Provider words that mean the payout may still go out. */
    private const array IN_FLIGHT = ['creating', 'waiting', 'processing', 'sending', 'unconfirmed'];

    public function __construct(
        private readonly PayoutMethodRegistry $payoutMethods,
        private readonly WithdrawalService $withdrawals,
    ) {}

    public function providerFor(PayoutMethod $method): ?PayoutProvider
    {
        if ($method->provider === null || ! isset(self::PROVIDERS[$method->provider])) {
            return null;
        }

        $provider = app(self::PROVIDERS[$method->provider]);

        return $provider instanceof PayoutProvider ? $provider : null;
    }

    /**
     * Whether this request can go into a new provider batch sent by $staff.
     */
    public function canSend(WithdrawalRequest $withdrawal, User $staff): bool
    {
        if ($withdrawal->user_id === $staff->id || $withdrawal->isHeldForReview() || $withdrawal->isWithProvider()) {
            return false;
        }

        $mine = $withdrawal->status === WithdrawalStatus::Processing && $withdrawal->claimed_by === $staff->id;

        if ($withdrawal->status !== WithdrawalStatus::Pending && ! $mine) {
            return false;
        }

        $method = $this->payoutMethods->all()[$withdrawal->payout_method] ?? null;

        return $method !== null && $this->providerFor($method)?->isReady() === true;
    }

    /**
     * Whether staff may take this request back from the provider now.
     */
    public function canMoveToManual(WithdrawalRequest $withdrawal): bool
    {
        if ($withdrawal->status !== WithdrawalStatus::Processing || ! $withdrawal->isWithProvider()) {
            return false;
        }

        if (in_array($withdrawal->provider_status, ['failed', 'finished', 'rejected'], true)) {
            return true;
        }

        // Nobody confirmed the batch, and the provider has cancelled it by now.
        return $withdrawal->provider_verified_at === null && $this->unconfirmedExpired($withdrawal);
    }

    /**
     * Creates one provider batch from the chosen requests. Returns the
     * batch id, or null when the provider's answer was unclear (the
     * requests then wait until an unconfirmed batch would have been
     * cancelled).
     *
     * @param  list<string>  $withdrawalIds
     */
    public function send(User $staff, array $withdrawalIds): ?string
    {
        $this->assertStaff($staff);

        $max = max(1, (int) config('payouts.providers.nowpayments.max_batch', 50));
        $ids = array_slice(array_values(array_unique(array_filter($withdrawalIds, 'is_string'))), 0, $max);

        /** @var array{0: PayoutProvider, 1: string, 2: Collection<int, WithdrawalRequest>}|null $claimed */
        $claimed = DB::transaction(fn () => WithdrawalWriteContext::run(fn () => $this->claimForSending($staff, $ids)));

        if ($claimed === null) {
            throw WithdrawalException::because(WithdrawalErrorCode::NothingToSend);
        }

        [$provider, $providerName, $rows] = $claimed;

        $lines = $rows->map(function (WithdrawalRequest $w): ProviderPayoutLine {
            $method = $this->payoutMethods->all()[$w->payout_method];

            return new ProviderPayoutLine(
                withdrawalId: $w->id,
                currency: (string) $method->providerCurrency,
                address: $w->destination,
                amount: WithdrawalService::formatPayoutMinor(intdiv($w->amountToSend()->atomic(), 10 ** (6 - $method->payoutDecimals)), $method->payoutDecimals),
            );
        })->values()->all();

        try {
            $result = $provider->send($lines);
        } catch (GatewayException $exception) {
            report($exception);
            $this->updateRows($rows, function (WithdrawalRequest $w): void {
                $this->backToStaff($w, 'The payout provider refused or could not be reached, and nothing was sent. Pay by hand or send again.');
            });

            throw WithdrawalException::because(WithdrawalErrorCode::ProviderUnavailable, $exception);
        } catch (ProviderPayoutUncertainException $exception) {
            report($exception);
            $this->updateRows($rows, function (WithdrawalRequest $w): void {
                $w->provider_status = 'unconfirmed';
                $w->provider_error = 'The payout provider did not answer clearly. Nothing is sent unless the batch is confirmed, so this comes back to you once an unconfirmed batch would have been cancelled.';
            });

            return null;
        }

        $this->updateRows($rows, function (WithdrawalRequest $w) use ($result): void {
            $item = collect($result->items)->first(fn (ProviderPayoutItem $i): bool => $i->externalId === $w->id);

            if ($item === null) {
                $w->provider_batch_id = $result->batchId;
                $w->provider_status = 'unconfirmed';
                $w->provider_error = 'The payout provider\'s batch did not list this request.';

                return;
            }

            $w->provider_batch_id = $result->batchId;
            $w->provider_payout_id = $item->payoutId;
            $w->provider_status = $item->status;
            $w->provider_checked_at = Carbon::now();
        });

        return $result->batchId;
    }

    /**
     * Confirms a batch with its 2FA code so the provider sends it.
     */
    public function verify(User $staff, string $batchId, string $code): void
    {
        $this->assertStaff($staff);

        $code = trim($code);

        if (preg_match('/^\d{4,10}$/', $code) !== 1) {
            throw WithdrawalException::because(WithdrawalErrorCode::ProviderCodeRejected);
        }

        $rows = WithdrawalRequest::query()
            ->where('provider_batch_id', $batchId)
            ->where('status', WithdrawalStatus::Processing->value)
            ->whereNotNull('provider')
            ->whereNull('provider_verified_at')
            ->get();

        if ($rows->isEmpty()) {
            throw WithdrawalException::because(WithdrawalErrorCode::InvalidState);
        }

        $provider = $this->providerForRow($rows->first());

        if ($provider === null || ! $provider->isReady()) {
            throw WithdrawalException::because(WithdrawalErrorCode::ProviderNotReady);
        }

        try {
            $accepted = $provider->verify($batchId, $code);
        } catch (GatewayException $exception) {
            report($exception);

            throw WithdrawalException::because(WithdrawalErrorCode::ProviderUnavailable, $exception);
        }

        if (! $accepted) {
            throw WithdrawalException::because(WithdrawalErrorCode::ProviderCodeRejected);
        }

        $this->updateRows($rows, function (WithdrawalRequest $w) use ($staff): void {
            $before = ['provider_status' => $w->provider_status, 'provider_verified_at' => null];
            $w->provider_verified_at = Carbon::now();
            $w->provider_error = null;
            $this->audit($staff, 'withdrawal.provider_confirmed', $w, $before, 'Confirmed the payout batch with its 2FA code', $w->id.':confirm');
        });
    }

    /**
     * Asks the provider about one batch and applies the answer. Returns
     * false when the provider couldn't be asked.
     */
    public function sync(string $batchId): bool
    {
        $rows = WithdrawalRequest::query()
            ->where('provider_batch_id', $batchId)
            ->where('status', WithdrawalStatus::Processing->value)
            ->whereNotNull('provider')
            ->get();

        if ($rows->isEmpty()) {
            return true;
        }

        $provider = $this->providerForRow($rows->first());
        $result = $provider?->status($batchId);

        if ($result === null) {
            $this->updateRows($rows, fn (WithdrawalRequest $w) => $w->provider_checked_at = Carbon::now());

            return false;
        }

        foreach ($rows as $row) {
            $item = $row->provider_payout_id !== null ? $result->itemFor($row->provider_payout_id) : null;

            try {
                $this->applyItem($row, $item);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return true;
    }

    /**
     * The scheduled pass (payouts:check-provider): checks batches not
     * checked recently, and gives back requests whose batch was never
     * confirmed or whose creation was unclear, once the provider has
     * cancelled them.
     *
     * @return array{batches: int, returned: int}
     */
    public function syncDue(): array
    {
        $cutoff = Carbon::now()->subMinutes(max(1, (int) config('payouts.provider_checks.recheck_minutes', 5)));

        $batches = WithdrawalRequest::query()
            ->where('status', WithdrawalStatus::Processing->value)
            ->whereNotNull('provider')
            ->whereNotNull('provider_batch_id')
            ->where(fn ($q) => $q->whereNull('provider_checked_at')->orWhere('provider_checked_at', '<=', $cutoff))
            ->distinct()
            ->limit(100)
            ->pluck('provider_batch_id');

        foreach ($batches as $batchId) {
            try {
                $this->sync((string) $batchId);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $returned = 0;

        $stale = WithdrawalRequest::query()
            ->where('status', WithdrawalStatus::Processing->value)
            ->whereNotNull('provider')
            ->whereNull('provider_verified_at')
            ->whereIn('provider_status', ['creating', 'unconfirmed', 'waiting'])
            ->where('provider_sent_at', '<=', Carbon::now()->subMinutes($this->expireMinutes()))
            ->limit(200)
            ->get();

        foreach ($stale as $row) {
            $this->updateRows(collect([$row]), function (WithdrawalRequest $w) use (&$returned): void {
                if ($w->isWithProvider() && $w->provider_verified_at === null && $this->unconfirmedExpired($w)) {
                    $this->backToStaff($w, 'Nobody confirmed this payout batch in time, so the payout provider cancelled it. Nothing was sent: pay by hand or send again.');
                    $returned++;
                }
            });
        }

        return ['batches' => $batches->count(), 'returned' => $returned];
    }

    /**
     * Takes a request back from the provider so staff can pay it by hand.
     */
    public function moveToManual(User $staff, WithdrawalRequest $withdrawal): WithdrawalRequest
    {
        $this->assertStaff($staff);

        return DB::transaction(fn () => WithdrawalWriteContext::run(function () use ($staff, $withdrawal): WithdrawalRequest {
            $locked = WithdrawalRequest::query()->whereKey($withdrawal->id)->lockForUpdate()->firstOrFail();

            if ($locked->user_id === $staff->id) {
                throw WithdrawalException::because(WithdrawalErrorCode::SelfProcessing);
            }

            if (! $this->canMoveToManual($locked)) {
                throw WithdrawalException::because(
                    $locked->isWithProvider() ? WithdrawalErrorCode::ProviderStillSending : WithdrawalErrorCode::InvalidState,
                );
            }

            $before = ['provider' => $locked->provider, 'provider_status' => $locked->provider_status, 'claimed_by' => $locked->claimed_by];
            $status = $locked->provider_status;

            $this->backToStaff($locked, $status === 'finished'
                ? 'The payout provider reports this payout sent but its details did not match. Check the provider dashboard and record the transaction hash by hand.'
                : 'Moved back to manual payment after the payout provider could not send it.');
            $locked->claimed_by = $staff->id;
            $locked->claimed_at = Carbon::now();
            $locked->save();

            $this->audit($staff, 'withdrawal.provider_moved_to_manual', $locked, $before, 'Moved back to manual payment (provider said '.($status ?? 'nothing').')', $locked->id.':manual:'.Carbon::now()->getTimestampMs());

            return $locked;
        }));
    }

    /**
     * Ellipzo's balances with each ready provider, for the payout queue.
     *
     * @return array<string, array<string, string>|null>
     */
    public function balances(): array
    {
        $out = [];

        foreach ($this->payoutMethods->all() as $method) {
            $provider = $this->providerFor($method);

            if ($provider !== null && $provider->isReady() && ! array_key_exists((string) $method->provider, $out)) {
                $out[(string) $method->provider] = $provider->balances();
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $ids
     * @return array{0: PayoutProvider, 1: string, 2: Collection<int, WithdrawalRequest>}|null
     */
    private function claimForSending(User $staff, array $ids): ?array
    {
        $rows = WithdrawalRequest::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
        $chosen = collect();
        $providerName = null;
        $provider = null;

        foreach ($rows as $row) {
            if (! $this->canSend($row, $staff)) {
                continue;
            }

            $method = $this->payoutMethods->all()[$row->payout_method];

            // One batch goes to one provider.
            if ($providerName !== null && $method->provider !== $providerName) {
                continue;
            }

            $providerName = $method->provider;
            $provider = $this->providerFor($method);
            $chosen->push($row);
        }

        if ($chosen->isEmpty() || $provider === null || $providerName === null) {
            return null;
        }

        foreach ($chosen as $row) {
            $before = ['status' => $row->status->value, 'claimed_by' => $row->claimed_by];

            $row->status = WithdrawalStatus::Processing;
            $row->claimed_by = $staff->id;
            $row->claimed_at = Carbon::now();
            $row->provider = $providerName;
            $row->provider_batch_id = null;
            $row->provider_payout_id = null;
            $row->provider_status = 'creating';
            $row->provider_error = null;
            $row->provider_sent_by = $staff->id;
            $row->provider_sent_at = Carbon::now();
            $row->provider_verified_at = null;
            $row->provider_checked_at = null;
            $row->save();

            $this->audit($staff, 'withdrawal.sent_to_provider', $row, $before, 'Sent to '.$providerName.' for automatic payout', $row->id.':provider:'.$row->provider_sent_at->getTimestampMs());
        }

        return [$provider, $providerName, $chosen];
    }

    private function applyItem(WithdrawalRequest $row, ?ProviderPayoutItem $item): void
    {
        if ($item === null) {
            $this->updateRows(collect([$row]), fn (WithdrawalRequest $w) => $w->provider_checked_at = Carbon::now());

            return;
        }

        if ($item->status === 'finished' && $item->hash !== null) {
            $method = $this->payoutMethods->all()[$row->payout_method] ?? null;
            $payoutMinor = $method !== null ? $this->matchingPayoutMinor($row, $method, $item) : null;

            if ($payoutMinor === null) {
                $this->updateRows(collect([$row]), function (WithdrawalRequest $w): void {
                    $w->provider_status = 'finished';
                    $w->provider_error = 'The payout provider reports a payout whose address, coin or amount does not match this request. Check it before recording anything.';
                    $w->provider_checked_at = Carbon::now();
                });

                return;
            }

            try {
                $this->withdrawals->markPaidFromProvider($row, $item->hash, $payoutMinor);
            } catch (WithdrawalException $exception) {
                $this->updateRows(collect([$row]), function (WithdrawalRequest $w) use ($exception): void {
                    $w->provider_status = 'finished';
                    $w->provider_error = substr('Sent by the provider, but it could not be recorded: '.$exception->getMessage(), 0, 255);
                    $w->provider_checked_at = Carbon::now();
                });
            }

            return;
        }

        $this->updateRows(collect([$row]), function (WithdrawalRequest $w) use ($item): void {
            match ($item->status) {
                'rejected' => $this->backToStaff($w, substr('The payout provider rejected this payout'.($item->error !== null ? ': '.$item->error : '').'. Nothing was sent: pay by hand or send again.', 0, 255)),
                'failed' => $this->markFailed($w, $item->error),
                default => $w->provider_status = in_array($item->status, self::IN_FLIGHT, true) || $item->status === 'finished' ? $item->status : 'processing',
            };

            $w->provider_checked_at = Carbon::now();
        });
    }

    private function markFailed(WithdrawalRequest $w, ?string $error): void
    {
        $w->provider_status = 'failed';
        $w->provider_error = substr('The payout provider reports this payout failed'.($error !== null ? ': '.$error : '').'. Check with the provider before paying it another way.', 0, 255);
    }

    /**
     * The sent amount in the method's payout decimals, when the provider's
     * payout matches this request's address, coin and amount; else null.
     */
    private function matchingPayoutMinor(WithdrawalRequest $row, PayoutMethod $method, ProviderPayoutItem $item): ?int
    {
        $expectedMinor = intdiv($row->amountToSend()->atomic(), 10 ** (6 - $method->payoutDecimals));

        $address = $item->address !== null && $method->network !== null ? $method->network->normaliseAddress($item->address) : null;
        $amountMinor = $item->amount !== null ? WithdrawalService::payoutMinor($item->amount, $method->payoutDecimals) : null;

        if ($address === null
            || $address !== $method->network?->normaliseAddress($row->destination)
            || $item->currency !== strtolower((string) $method->providerCurrency)
            || $amountMinor !== $expectedMinor
        ) {
            return null;
        }

        return $expectedMinor;
    }

    private function backToStaff(WithdrawalRequest $w, string $reason): void
    {
        $w->provider = null;
        $w->provider_batch_id = null;
        $w->provider_payout_id = null;
        $w->provider_status = null;
        $w->provider_verified_at = null;
        $w->provider_error = substr($reason, 0, 255);
    }

    private function unconfirmedExpired(WithdrawalRequest $w): bool
    {
        return $w->provider_sent_at !== null && $w->provider_sent_at->lte(Carbon::now()->subMinutes($this->expireMinutes()));
    }

    private function expireMinutes(): int
    {
        return max(61, (int) config('payouts.provider_checks.unverified_expire_minutes', 90));
    }

    private function providerForRow(WithdrawalRequest $row): ?PayoutProvider
    {
        $class = self::PROVIDERS[(string) $row->provider] ?? null;

        return $class !== null ? app($class) : null;
    }

    /**
     * Applies a change to each row with the row locked, one transaction.
     *
     * @param  Collection<int, WithdrawalRequest>  $rows
     */
    private function updateRows(Collection $rows, callable $change): void
    {
        DB::transaction(fn () => WithdrawalWriteContext::run(function () use ($rows, $change): void {
            foreach ($rows as $row) {
                $locked = WithdrawalRequest::query()->whereKey($row->id)->lockForUpdate()->first();

                if ($locked === null || $locked->status !== WithdrawalStatus::Processing) {
                    continue;
                }

                $change($locked);
                $locked->save();
                $row->setRawAttributes($locked->getAttributes(), true);
            }
        }));
    }

    private function assertStaff(User $staff): void
    {
        if (! $staff->can(WithdrawalService::PERMISSION_PROCESS)) {
            throw WithdrawalException::because(WithdrawalErrorCode::NotPermitted);
        }
    }

    /**
     * @param  array<string, mixed>  $before
     */
    private function audit(User $staff, string $action, WithdrawalRequest $w, array $before, string $reason, string $entityKey): void
    {
        AuditEvent::record(
            actor: $staff,
            action: $action,
            entityType: 'withdrawal_request',
            entityId: null,
            before: $before,
            after: [
                'status' => $w->status->value,
                'claimed_by' => $w->claimed_by,
                'provider' => $w->provider,
                'provider_batch_id' => $w->provider_batch_id,
                'provider_status' => $w->provider_status,
            ],
            reason: $reason,
            correlationId: $w->correlation_id,
            entityKey: $entityKey,
        );
    }
}
