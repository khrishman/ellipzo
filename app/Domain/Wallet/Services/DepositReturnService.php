<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services;

use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Contracts\RefundableDepositGateway;
use App\Domain\Wallet\Data\GatewayReturn;
use App\Domain\Wallet\Data\PostLedgerEntryCommand;
use App\Domain\Wallet\Data\PostLedgerTransactionCommand;
use App\Domain\Wallet\Enums\DepositErrorCode;
use App\Domain\Wallet\Enums\DepositReturnKind;
use App\Domain\Wallet\Enums\DepositReturnStatus;
use App\Domain\Wallet\Enums\DepositStatus;
use App\Domain\Wallet\Enums\LedgerEntryType;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Enums\RelatedEntityType;
use App\Domain\Wallet\Exceptions\DepositException;
use App\Domain\Wallet\Models\DepositRequest;
use App\Domain\Wallet\Models\DepositReturn;
use App\Domain\Wallet\Models\WalletAccount;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * The only path by which a refund or chargeback on a credited card deposit
 * reaches the ledger.
 *
 * sync() asks the card provider (RefundableDepositGateway::returns(),
 * server to server) about every refund and chargeback on one deposit and
 * applies what is new:
 *
 *   money taken back -> deposit_return          advertising_available -> provider clearing (deposit-<method>)
 *   money given back -> deposit_return_restore  provider clearing -> advertising_available
 *
 * An advertiser may already have spent the money on campaigns. Then as
 * much as the advertising balance holds is taken now and the rest is
 * recorded as still owed on the deposit_returns row; collect() takes more
 * whenever the balance has money again (deposits:collect-returns, or staff
 * pressing "Collect now"). Nothing is ever taken from money reserved for a
 * live campaign, so workers' rewards stay safe, and no balance goes below
 * zero. While money is owed, or after any chargeback, the advertiser can't
 * start another card payment.
 *
 * Each step is one database transaction that locks the deposit row, then
 * the advertiser's advertising_available account and the provider clearing
 * account. One provider refund or dispute id is recorded once (unique
 * index), and the total recorded for a deposit never exceeds what was
 * credited for it.
 */
final class DepositReturnService
{
    public const string PERMISSION_COLLECT = 'deposits.approve';

    public function __construct(
        private readonly LedgerPostingEngine $ledgerPostingEngine,
        private readonly WalletAccountProvisioner $walletAccountProvisioner,
        private readonly DepositMethodRegistry $depositMethods,
        private readonly LedgerBalanceReader $balanceReader,
    ) {}

    /**
     * Asks the provider about refunds and chargebacks on this deposit and
     * records anything new. Returns false when the provider couldn't be
     * asked (nothing changed; try again later). Safe to call any number
     * of times.
     */
    public function sync(DepositRequest $deposit): bool
    {
        if ($deposit->status !== DepositStatus::Approved || ! $deposit->isOnline() || $deposit->credit_transaction_id === null) {
            return true;
        }

        $method = $this->depositMethods->find($deposit->deposit_method);
        $gateway = $method !== null ? $this->depositMethods->gatewayFor($method) : null;

        if ($method === null || ! $method->card || ! $gateway instanceof RefundableDepositGateway) {
            return true;
        }

        $returns = $gateway->returns($deposit);

        if ($returns === null) {
            return false;
        }

        if ($returns === []) {
            return true;
        }

        DB::transaction(function () use ($deposit, $returns): void {
            DepositWriteContext::run(function () use ($deposit, $returns): void {
                $locked = DepositRequest::query()->whereKey($deposit->id)->lockForUpdate()->firstOrFail();
                [$available, $clearing] = $this->lockAccounts($locked);

                foreach ($returns as $return) {
                    $this->apply($locked, $return, $available, $clearing);
                }
            });
        });

        return true;
    }

    /**
     * Takes whatever is still owed on one return from the advertiser's
     * advertising balance, as far as the balance goes. Returns the amount
     * taken. $staff is set when a staff member pressed "Collect now".
     */
    public function collect(DepositReturn $return, ?User $staff = null): Money
    {
        if ($staff !== null && ! $staff->can(self::PERMISSION_COLLECT)) {
            throw DepositException::because(DepositErrorCode::NotPermitted);
        }

        return DB::transaction(function () use ($return, $staff): Money {
            return DepositWriteContext::run(function () use ($return, $staff): Money {
                $deposit = DepositRequest::query()->whereKey($return->deposit_request_id)->lockForUpdate()->firstOrFail();
                [$available, $clearing] = $this->lockAccounts($deposit);
                $locked = DepositReturn::query()->whereKey($return->id)->lockForUpdate()->firstOrFail();

                $before = $locked->collected_atomic;
                $taken = $this->take($deposit, $locked, $available, $clearing, $staff);

                if ($staff !== null && $taken->isPositive()) {
                    AuditEvent::record(
                        actor: $staff,
                        action: 'deposit_return.collected',
                        entityType: 'deposit_return',
                        entityId: $locked->id,
                        before: ['collected_atomic' => $before],
                        after: ['collected_atomic' => $locked->collected_atomic, 'status' => $locked->status->value],
                        reason: 'Collected money still owed on a card refund or chargeback',
                        entityKey: $locked->id.':collect:'.$locked->collect_count,
                    );
                }

                return $taken;
            });
        });
    }

    /**
     * The scheduled pass (deposits:collect-returns): asks the provider
     * again about recent card deposits, then collects what is still owed.
     *
     * @return array{checked: int, failed: int, collected: int}
     */
    public function runScheduled(int $limit = 500): array
    {
        $cardKeys = array_values(array_map(
            fn ($method): string => $method->key,
            array_filter($this->depositMethods->all(), fn ($method): bool => $method->card),
        ));

        $checked = 0;
        $failed = 0;

        if ($cardKeys !== []) {
            $since = Carbon::now()->subDays(max(1, (int) config('deposits.returns.recheck_days', 120)));

            $deposits = DepositRequest::query()
                ->whereIn('deposit_method', $cardKeys)
                ->where('status', DepositStatus::Approved->value)
                ->whereNotNull('gateway_transaction_id')
                ->where('approved_at', '>=', $since)
                ->orderBy('approved_at')
                ->orderBy('id')
                ->limit(max(1, $limit))
                ->get();

            foreach ($deposits as $deposit) {
                try {
                    $this->sync($deposit) ? $checked++ : $failed++;
                } catch (Throwable $exception) {
                    report($exception);
                    $failed++;
                }
            }
        }

        $collected = 0;

        foreach (DepositReturn::query()->where('status', DepositReturnStatus::Outstanding->value)->orderBy('created_at')->limit(max(1, $limit))->get() as $return) {
            try {
                if ($this->collect($return)->isPositive()) {
                    $collected++;
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return ['checked' => $checked, 'failed' => $failed, 'collected' => $collected];
    }

    /**
     * Whether this advertiser is kept off card payments: any chargeback,
     * or money still owed on a refund.
     */
    public function blocksCardFor(User $user): bool
    {
        return DepositReturn::query()
            ->where('user_id', $user->id)
            ->where(fn ($query) => $query
                ->where('kind', DepositReturnKind::Chargeback->value)
                ->orWhere('status', DepositReturnStatus::Outstanding->value))
            ->exists();
    }

    /**
     * Money still owed across every return, in USD atomic units.
     */
    public function owedTotalAtomic(?User $user = null): int
    {
        return (int) DepositReturn::query()
            ->where('status', DepositReturnStatus::Outstanding->value)
            ->when($user !== null, fn ($query) => $query->where('user_id', $user->id))
            ->sum(DB::raw('amount_atomic - collected_atomic'));
    }

    private function apply(DepositRequest $deposit, GatewayReturn $return, WalletAccount $available, WalletAccount $clearing): void
    {
        $existing = DepositReturn::query()
            ->where('deposit_method', $deposit->deposit_method)
            ->where('provider_reference', $return->reference)
            ->lockForUpdate()
            ->first();

        if ($existing !== null && $existing->deposit_request_id !== $deposit->id) {
            // The provider's id is already recorded on another deposit:
            // never move money on a mismatch.
            report(new RuntimeException("Provider return {$return->reference} is recorded on another deposit."));

            return;
        }

        if ($existing === null) {
            $amount = $this->capped($deposit, DepositService::creditFor($return->amountMinor, 10_000));

            $row = new DepositReturn;
            $row->deposit_request_id = $deposit->id;
            $row->user_id = $deposit->user_id;
            $row->deposit_method = $deposit->deposit_method;
            $row->kind = $return->kind;
            $row->provider_reference = $return->reference;
            $row->provider_status = $return->providerStatus;
            $row->amount_atomic = $amount->atomic();
            $row->collected_atomic = 0;

            if ($return->moneyBack || $amount->isZero()) {
                // Taken and given back before Ellipzo ever saw it (or
                // nothing left to take): recorded for staff, nothing moves.
                $row->status = DepositReturnStatus::Restored;
                $row->restored_at = Carbon::now();
                $row->save();

                return;
            }

            $row->status = DepositReturnStatus::Outstanding;
            $row->save();

            $this->take($deposit, $row, $available, $clearing, null);

            return;
        }

        if ($existing->provider_status !== $return->providerStatus && $existing->status !== DepositReturnStatus::Restored) {
            $existing->provider_status = $return->providerStatus;
        }

        if ($return->moneyBack && $existing->status !== DepositReturnStatus::Restored) {
            $this->restore($deposit, $existing, $available, $clearing);

            return;
        }

        if ($existing->isDirty()) {
            $existing->save();
        }
    }

    /**
     * Takes up to what is owed on one return from advertising_available.
     */
    private function take(DepositRequest $deposit, DepositReturn $row, WalletAccount $available, WalletAccount $clearing, ?User $staff): Money
    {
        $owed = $row->owedAtomic();
        $balance = $this->balanceReader->currentBalance($available)->balance;
        $takeAtomic = min($owed, max(0, $balance->atomic()));

        if ($takeAtomic <= 0) {
            return Money::zero(Currency::USD);
        }

        $take = Money::fromAtomic($takeAtomic, Currency::USD);
        $row->collect_count = $row->collect_count + 1;

        $this->ledgerPostingEngine->post(new PostLedgerTransactionCommand(
            type: LedgerTransactionType::DepositReturn,
            businessReference: LedgerTransactionType::DepositReturn->value.':'.$row->id.':'.$row->collect_count,
            correlationId: $deposit->correlation_id,
            description: $row->kind->label().' on a card deposit',
            actor: $staff,
            relatedEntityType: RelatedEntityType::DepositReturn,
            relatedEntityId: $row->id,
            entries: [
                new PostLedgerEntryCommand($available->id, LedgerEntryType::Debit, $take),
                new PostLedgerEntryCommand($clearing->id, LedgerEntryType::Credit, $take),
            ],
        ));

        $row->collected_atomic = $row->collected_atomic + $takeAtomic;
        $row->status = $row->collected_atomic === $row->amount_atomic ? DepositReturnStatus::Collected : DepositReturnStatus::Outstanding;
        $row->save();

        return $take;
    }

    /**
     * The provider gave the money back (a chargeback Ellipzo won): whatever
     * was taken goes back to the advertiser, and nothing more is owed.
     */
    private function restore(DepositRequest $deposit, DepositReturn $row, WalletAccount $available, WalletAccount $clearing): void
    {
        if ($row->collected_atomic > 0) {
            $amount = Money::fromAtomic($row->collected_atomic, Currency::USD);

            $this->ledgerPostingEngine->post(new PostLedgerTransactionCommand(
                type: LedgerTransactionType::DepositReturnRestore,
                businessReference: LedgerTransactionType::DepositReturnRestore->value.':'.$row->id,
                correlationId: $deposit->correlation_id,
                description: 'Chargeback on a card deposit returned by the provider',
                actor: null,
                relatedEntityType: RelatedEntityType::DepositReturn,
                relatedEntityId: $row->id,
                entries: [
                    new PostLedgerEntryCommand($clearing->id, LedgerEntryType::Debit, $amount),
                    new PostLedgerEntryCommand($available->id, LedgerEntryType::Credit, $amount),
                ],
            ));
        }

        $row->status = DepositReturnStatus::Restored;
        $row->restored_at = Carbon::now();
        $row->save();
    }

    /**
     * A new return's amount, capped so everything recorded for the deposit
     * (and not given back) never exceeds what was credited for it.
     */
    private function capped(DepositRequest $deposit, Money $amount): Money
    {
        $recorded = (int) DepositReturn::query()
            ->where('deposit_request_id', $deposit->id)
            ->where('status', '!=', DepositReturnStatus::Restored->value)
            ->sum('amount_atomic');

        $room = max(0, (int) $deposit->credited_amount_atomic - $recorded);

        return Money::fromAtomic(min($amount->atomic(), $room), Currency::USD);
    }

    /**
     * @return array{0: WalletAccount, 1: WalletAccount}
     */
    private function lockAccounts(DepositRequest $deposit): array
    {
        $method = $this->depositMethods->find($deposit->deposit_method);
        $accounts = $this->walletAccountProvisioner->provisionUserAccountsWithinTransaction($deposit->user()->firstOrFail());
        $clearing = $this->walletAccountProvisioner->providerClearingAccount(
            $method?->clearingAccountIdentifier() ?? 'deposit-'.$deposit->deposit_method,
        );

        $available = WalletAccount::query()->whereKey($accounts->advertisingAvailable->id)->lockForUpdate()->firstOrFail();
        $clearing = WalletAccount::query()->whereKey($clearing->id)->lockForUpdate()->firstOrFail();

        return [$available, $clearing];
    }
}
