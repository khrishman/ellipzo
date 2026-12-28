<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services;

use App\Domain\Notification\Services\Notifier;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Data\DepositLimits;
use App\Domain\Wallet\Data\DepositMethod;
use App\Domain\Wallet\Data\PostLedgerEntryCommand;
use App\Domain\Wallet\Data\PostLedgerTransactionCommand;
use App\Domain\Wallet\Enums\DepositErrorCode;
use App\Domain\Wallet\Enums\DepositStatus;
use App\Domain\Wallet\Enums\LedgerEntryType;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Enums\RelatedEntityType;
use App\Domain\Wallet\Exceptions\DepositException;
use App\Domain\Wallet\Models\DepositRequest;
use App\Domain\Wallet\Models\WalletAccount;
use App\Enums\EligibilityStatus;
use App\Models\AuditEvent;
use App\Models\User;
use App\Support\CountryCapabilityResolver;
use App\Support\EligibilityAssessor;
use finfo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * The only path by which an advertiser's deposit reaches their balance.
 *
 * Manual deposits (eSewa and Khalti at launch): the advertiser pays
 * Ellipzo's wallet and sends a request with the wallet's transaction ID.
 * Finance staff claim it, find the payment in the merchant wallet, and
 * approve it with the amount that really arrived and an NPR-per-USD rate,
 * or reject it with a reason the advertiser can read.
 *
 * Approval is the only step that moves money, through one
 * LedgerPostingEngine::post() call:
 *
 *   approve -> deposit_credit   provider clearing (deposit-<method>) -> advertising_available
 *
 * Every step is one database transaction that locks the deposit row (and,
 * on request, the advertiser's advertising_available account) before it
 * reads anything it decides on. The credit's business reference is derived
 * from the deposit id, so it can never be posted twice, and a unique index
 * on (deposit_method, reference_lock) means one wallet transaction ID can
 * be credited at most once.
 */
final class DepositService
{
    public const string PERMISSION_REVIEW = 'deposits.review';

    public const string PERMISSION_PROCESS = 'deposits.approve';

    private const string AUDIT_ENTITY_TYPE = 'deposit_request';

    private const array PROOF_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** Largest amount staff can record as received: NPR 100,000,000.00. */
    private const int MAX_RECEIVED_MINOR = 10_000_000_000;

    public function __construct(
        private readonly LedgerPostingEngine $ledgerPostingEngine,
        private readonly WalletAccountProvisioner $walletAccountProvisioner,
        private readonly DepositMethodRegistry $depositMethods,
        private readonly EligibilityAssessor $eligibilityAssessor,
        private readonly CountryCapabilityResolver $countryCapabilityResolver,
        private readonly Notifier $notifier,
    ) {}

    // ---------------------------------------------------------------
    // Advertiser actions
    // ---------------------------------------------------------------

    public function request(User $user, string $methodKey, string $amount, string $reference, ?UploadedFile $proof = null): DepositRequest
    {
        $method = $this->depositMethods->find($methodKey);

        if ($method === null || ! $method->isAvailable()) {
            throw DepositException::because(DepositErrorCode::UnknownMethod);
        }

        $amountMinor = MinorAmount::parse($amount);

        if ($amountMinor === null) {
            throw DepositException::because(DepositErrorCode::InvalidAmount);
        }

        $limits = DepositLimits::fromConfig();

        if ($amountMinor < $limits->minimumMinor) {
            throw DepositException::because(DepositErrorCode::BelowMinimum);
        }

        if ($amountMinor > $limits->maximumMinor) {
            throw DepositException::because(DepositErrorCode::AboveMaximum);
        }

        $reference = trim($reference);

        if (! $method->acceptsReference($reference)) {
            throw DepositException::because(DepositErrorCode::InvalidReference);
        }

        $this->assertUserCanDeposit($user);

        if ($proof !== null) {
            $this->assertValidProof($proof);
        }

        $proofPath = null;

        if ($proof !== null) {
            $stored = $proof->store('deposit-proofs/'.$user->id, ['disk' => $this->proofDisk()]);

            if (! is_string($stored) || $stored === '') {
                throw DepositException::because(DepositErrorCode::InvalidProof);
            }

            $proofPath = $stored;
        }

        try {
            return DB::transaction(function () use ($user, $method, $amountMinor, $reference, $proofPath, $limits): DepositRequest {
                return DepositWriteContext::run(function () use ($user, $method, $amountMinor, $reference, $proofPath, $limits): DepositRequest {
                    $accounts = $this->walletAccountProvisioner->provisionUserAccountsWithinTransaction($user);

                    // Serialises every deposit request for this advertiser:
                    // the open-request count below is read only after this
                    // lock is held.
                    WalletAccount::query()->whereKey($accounts->advertisingAvailable->id)->lockForUpdate()->first();

                    if ($this->openCountFor($user) >= $limits->maxOpenPerUser) {
                        throw DepositException::because(DepositErrorCode::TooManyOpen);
                    }

                    $referenceKey = self::referenceKey($reference);

                    $taken = DepositRequest::query()
                        ->where('deposit_method', $method->key)
                        ->where('reference_lock', $referenceKey)
                        ->exists();

                    if ($taken) {
                        throw DepositException::because(DepositErrorCode::DuplicateReference);
                    }

                    $deposit = new DepositRequest;
                    $deposit->user_id = $user->id;
                    $deposit->deposit_method = $method->key;
                    $deposit->deposit_mode = $method->mode;
                    $deposit->amount_minor = $amountMinor;
                    $deposit->currency = $method->currency;
                    $deposit->external_reference = $reference;
                    $deposit->reference_key = $referenceKey;
                    $deposit->proof_path = $proofPath;
                    $deposit->status = DepositStatus::Pending;
                    $deposit->correlation_id = (string) Str::uuid();

                    try {
                        $deposit->save();
                    } catch (UniqueConstraintViolationException $exception) {
                        throw DepositException::because(DepositErrorCode::DuplicateReference, $exception);
                    }

                    $this->notifier->depositRequested($deposit);

                    return $deposit;
                });
            });
        } catch (Throwable $exception) {
            if ($proofPath !== null) {
                Storage::disk($this->proofDisk())->delete($proofPath);
            }

            throw $exception;
        }
    }

    public function cancel(User $user, DepositRequest $deposit): DepositRequest
    {
        return $this->inLockedTransaction($deposit, function (DepositRequest $locked) use ($user): DepositRequest {
            if ($locked->user_id !== $user->id) {
                throw DepositException::because(DepositErrorCode::NotPermitted);
            }

            if ($locked->status !== DepositStatus::Pending) {
                throw DepositException::because(DepositErrorCode::InvalidState);
            }

            $locked->status = DepositStatus::Cancelled;
            $locked->cancelled_at = Carbon::now();
            $locked->save();

            return $locked;
        });
    }

    // ---------------------------------------------------------------
    // Staff actions
    // ---------------------------------------------------------------

    /**
     * Takes a deposit off the shared queue so two staff members never
     * check and credit the same one. Claiming your own active claim again
     * is a no-op; a claim older than deposits.claim_timeout_minutes can be
     * taken over.
     */
    public function claim(User $staff, DepositRequest $deposit): DepositRequest
    {
        $this->assertStaffCanProcess($staff);

        return $this->inLockedTransaction($deposit, function (DepositRequest $locked) use ($staff): DepositRequest {
            $this->assertNotOwnDeposit($staff, $locked);

            if ($locked->status === DepositStatus::Processing) {
                if ($locked->claimed_by === $staff->id) {
                    return $locked;
                }

                if (! $this->claimHasExpired($locked)) {
                    throw DepositException::because(DepositErrorCode::ClaimedByAnother);
                }
            } elseif ($locked->status !== DepositStatus::Pending) {
                throw DepositException::because(DepositErrorCode::InvalidState);
            }

            $before = $this->auditState($locked);

            $locked->status = DepositStatus::Processing;
            $locked->claimed_by = $staff->id;
            $locked->claimed_at = Carbon::now();
            $locked->save();

            // A deposit can be claimed more than once (a stale claim taken
            // over), and audit_events allows one row per entity key and
            // action, so each claim gets its own key.
            $this->audit(
                $staff,
                'deposit.claimed',
                $locked,
                $before,
                'Claimed for checking',
                entityKey: $locked->id.':claim:'.$staff->id.':'.$locked->claimed_at->getTimestampMs(),
            );

            return $locked;
        });
    }

    /**
     * Credits the advertiser once staff have found the payment in the
     * merchant wallet. $receivedAmount is what really arrived (defaults to
     * what the advertiser said they sent); $rate is NPR per 1 USD
     * (defaults to deposits.npr_per_usd). Both are kept on the deposit.
     * The USD credit is rounded down to the cent.
     */
    public function approve(User $staff, DepositRequest $deposit, ?string $receivedAmount = null, ?string $rate = null): DepositRequest
    {
        $this->assertStaffCanProcess($staff);

        [$rateString, $rateE4, $rateSource] = $this->resolveRate($rate);

        $receivedAmount = $receivedAmount === null ? '' : trim($receivedAmount);
        $receivedMinor = null;

        if ($receivedAmount !== '') {
            $receivedMinor = MinorAmount::parse($receivedAmount);

            if ($receivedMinor === null || $receivedMinor > self::MAX_RECEIVED_MINOR) {
                throw DepositException::because(DepositErrorCode::InvalidReceivedAmount);
            }
        }

        return $this->inLockedTransaction($deposit, function (DepositRequest $locked) use ($staff, $receivedMinor, $rateString, $rateE4, $rateSource): DepositRequest {
            $this->assertNotOwnDeposit($staff, $locked);

            if ($locked->status !== DepositStatus::Processing) {
                throw DepositException::because(DepositErrorCode::InvalidState);
            }

            if ($locked->claimed_by !== $staff->id) {
                throw DepositException::because(DepositErrorCode::ClaimedByAnother);
            }

            $method = $this->methodFor($locked);
            $receivedMinor ??= $locked->amount_minor;
            $credit = self::creditFor($receivedMinor, $rateE4);

            if ($credit->atomic() < 10_000) {
                throw DepositException::because(DepositErrorCode::CreditTooSmall);
            }

            $accounts = $this->walletAccountProvisioner->provisionUserAccountsWithinTransaction($locked->user()->firstOrFail());
            $clearing = $this->walletAccountProvisioner->providerClearingAccount($method->clearingAccountIdentifier());

            $before = $this->auditState($locked);

            $posted = $this->ledgerPostingEngine->post(new PostLedgerTransactionCommand(
                type: LedgerTransactionType::DepositCredit,
                businessReference: LedgerTransactionType::DepositCredit->value.':'.$locked->id,
                correlationId: $locked->correlation_id,
                description: "Deposit by {$method->label}",
                actor: $staff,
                relatedEntityType: RelatedEntityType::DepositIntent,
                relatedEntityId: $locked->id,
                entries: [
                    new PostLedgerEntryCommand($clearing->id, LedgerEntryType::Debit, $credit),
                    new PostLedgerEntryCommand($accounts->advertisingAvailable->id, LedgerEntryType::Credit, $credit),
                ],
            ));

            $locked->status = DepositStatus::Approved;
            $locked->received_amount_minor = $receivedMinor;
            $locked->exchange_rate = $rateString;
            $locked->exchange_rate_source = $rateSource;
            $locked->credited_amount_atomic = $credit->atomic();
            $locked->credit_transaction_id = $posted->transaction->id;
            $locked->processed_by = $staff->id;
            $locked->approved_at = Carbon::now();
            $locked->save();

            $this->audit($staff, 'deposit.approved', $locked, $before, 'Payment found in the merchant wallet');

            $this->notifier->depositApproved($locked);

            return $locked;
        });
    }

    /**
     * Closes the request without moving money. The reason is shown to the
     * advertiser, so it should say what they can do about it.
     */
    public function reject(User $staff, DepositRequest $deposit, string $reason): DepositRequest
    {
        $this->assertStaffCanProcess($staff);

        $reason = trim($reason);

        if ($reason === '' || strlen($reason) > 255 || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw DepositException::because(DepositErrorCode::InvalidReason);
        }

        return $this->inLockedTransaction($deposit, function (DepositRequest $locked) use ($staff, $reason): DepositRequest {
            $this->assertNotOwnDeposit($staff, $locked);

            if (! $locked->status->isOpen()) {
                throw DepositException::because(DepositErrorCode::InvalidState);
            }

            if ($locked->status === DepositStatus::Processing
                && $locked->claimed_by !== $staff->id
                && ! $this->claimHasExpired($locked)
            ) {
                throw DepositException::because(DepositErrorCode::ClaimedByAnother);
            }

            $before = $this->auditState($locked);

            $locked->status = DepositStatus::Rejected;
            $locked->rejection_reason = $reason;
            $locked->processed_by = $staff->id;
            $locked->rejected_at = Carbon::now();
            $locked->save();

            $this->audit($staff, 'deposit.rejected', $locked, $before, $reason);

            $this->notifier->depositRejected($locked);

            return $locked;
        });
    }

    // ---------------------------------------------------------------
    // Reads
    // ---------------------------------------------------------------

    public function openCountFor(User $user): int
    {
        return DepositRequest::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [DepositStatus::Pending->value, DepositStatus::Processing->value])
            ->count();
    }

    /**
     * Null when the user can request a deposit right now (ignoring limits),
     * otherwise the reason they can't.
     */
    public function eligibilityProblem(User $user): ?DepositErrorCode
    {
        try {
            $this->assertUserCanDeposit($user);
        } catch (DepositException $exception) {
            return $exception->reason;
        }

        return null;
    }

    public function claimHasExpired(DepositRequest $deposit): bool
    {
        if ($deposit->claimed_at === null) {
            return true;
        }

        $timeout = max(1, (int) config('deposits.claim_timeout_minutes', 30));

        return $deposit->claimed_at->lte(Carbon::now()->subMinutes($timeout));
    }

    /**
     * How many other requests with the same method and transaction ID
     * were rejected before - a sign of a made-up or reused ID.
     */
    public function earlierRejectionsFor(DepositRequest $deposit): int
    {
        return DepositRequest::query()
            ->where('deposit_method', $deposit->deposit_method)
            ->where('reference_key', $deposit->reference_key)
            ->where('status', DepositStatus::Rejected->value)
            ->whereKeyNot($deposit->getKey())
            ->count();
    }

    /**
     * The configured NPR-per-USD rate as a normalised string, or null when
     * none (or an invalid one) is set.
     */
    public function defaultRate(): ?string
    {
        $configured = config('deposits.npr_per_usd');

        if ($configured === null || trim((string) $configured) === '') {
            return null;
        }

        return self::parseRate((string) $configured)[0] ?? null;
    }

    public function proofDisk(): string
    {
        return (string) config('deposits.proof.disk', 'local');
    }

    /**
     * USD for an amount in NPR minor units at a rate held as NPR-per-USD
     * x 10,000, rounded down to the cent.
     */
    public static function creditFor(int $receivedMinor, int $rateE4): Money
    {
        // USD atomic (6 decimals) = (minor / 100) / (rateE4 / 10,000) x 10^6.
        // receivedMinor is capped at 10^10, so this stays inside 64 bits.
        $atomic = intdiv($receivedMinor * 100_000_000, $rateE4);

        return Money::fromAtomic($atomic - ($atomic % 10_000), Currency::USD);
    }

    // ---------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------

    private static function referenceKey(string $reference): string
    {
        return strtoupper($reference);
    }

    /**
     * @return array{0: string, 1: int, 2: string}
     */
    private function resolveRate(?string $rate): array
    {
        $rate = $rate === null ? '' : trim($rate);

        if ($rate !== '') {
            $parsed = self::parseRate($rate);

            if ($parsed === null) {
                throw DepositException::because(DepositErrorCode::InvalidRate);
            }

            return [$parsed[0], $parsed[1], 'staff'];
        }

        $configured = config('deposits.npr_per_usd');

        if ($configured === null || trim((string) $configured) === '') {
            throw DepositException::because(DepositErrorCode::RateRequired);
        }

        $parsed = self::parseRate((string) $configured);

        if ($parsed === null) {
            throw DepositException::because(DepositErrorCode::InvalidRate);
        }

        return [$parsed[0], $parsed[1], 'configured'];
    }

    /**
     * "133.5" -> ["133.5000", 1335000]. Accepts 1 to 10,000 NPR per USD
     * with up to four decimals.
     *
     * @return array{0: string, 1: int}|null
     */
    private static function parseRate(string $rate): ?array
    {
        if (preg_match('/^([1-9]\d{0,4})(?:\.(\d{1,4}))?$/', trim($rate), $matches) !== 1) {
            return null;
        }

        $fraction = str_pad($matches[2] ?? '', 4, '0');
        $e4 = ((int) $matches[1]) * 10_000 + (int) $fraction;

        if ($e4 < 10_000 || $e4 > 100_000_000) {
            return null;
        }

        return [$matches[1].'.'.$fraction, $e4];
    }

    private function assertValidProof(UploadedFile $proof): void
    {
        $maxBytes = max(1, (int) config('deposits.proof.max_kilobytes', 5120)) * 1024;

        if (! $proof->isValid() || $proof->getSize() === false || $proof->getSize() > $maxBytes) {
            throw DepositException::because(DepositErrorCode::InvalidProof);
        }

        // Sniff the file's own bytes, never the name or the browser's
        // claim, so a renamed script or SVG is refused.
        $path = $proof->getRealPath();
        $sniffed = is_string($path) && $path !== '' ? (new finfo(FILEINFO_MIME_TYPE))->file($path) : false;

        if (! in_array($sniffed, self::PROOF_MIME_TYPES, true)) {
            throw DepositException::because(DepositErrorCode::InvalidProof);
        }
    }

    private function assertUserCanDeposit(User $user): void
    {
        if ($this->eligibilityAssessor->assess($user)->status !== EligibilityStatus::Eligible) {
            throw DepositException::because(DepositErrorCode::NotEligible);
        }

        $capabilities = $this->countryCapabilityResolver->resolve($user->profile?->country_code);

        // Deposited money can only be spent on campaigns, so the country
        // needs advertising open as well as deposits.
        if (! $capabilities->depositsEnabled || ! $capabilities->advertisingEnabled) {
            throw DepositException::because(DepositErrorCode::CountryNotEnabled);
        }
    }

    private function assertStaffCanProcess(User $staff): void
    {
        if (! $staff->exists || ! $staff->can(self::PERMISSION_PROCESS) || $staff->account_status->blocksProtectedRoutes()) {
            throw DepositException::because(DepositErrorCode::NotPermitted);
        }
    }

    private function assertNotOwnDeposit(User $staff, DepositRequest $deposit): void
    {
        if ($deposit->user_id === $staff->id) {
            throw DepositException::because(DepositErrorCode::SelfProcessing);
        }
    }

    /**
     * @template T
     *
     * @param  callable(DepositRequest): T  $callback
     * @return T
     */
    private function inLockedTransaction(DepositRequest $deposit, callable $callback): mixed
    {
        return DB::transaction(function () use ($deposit, $callback) {
            return DepositWriteContext::run(function () use ($deposit, $callback) {
                $locked = DepositRequest::query()->whereKey($deposit->getKey())->lockForUpdate()->firstOrFail();

                return $callback($locked);
            });
        });
    }

    private function methodFor(DepositRequest $deposit): DepositMethod
    {
        $method = $this->depositMethods->find($deposit->deposit_method);

        if ($method === null) {
            // A method removed from config entirely (not just disabled)
            // while requests were still open - surfaces loudly rather than
            // guessing a clearing account.
            throw DepositException::because(DepositErrorCode::UnknownMethod);
        }

        return $method;
    }

    /**
     * @return array<string, string|int|null>
     */
    private function auditState(DepositRequest $deposit): array
    {
        return [
            'status' => $deposit->status->value,
            'claimed_by' => $deposit->claimed_by,
            'received_amount_minor' => $deposit->received_amount_minor,
            'exchange_rate' => $deposit->exchange_rate,
            'exchange_rate_source' => $deposit->exchange_rate_source,
            'credited_amount_atomic' => $deposit->credited_amount_atomic,
            'credit_transaction_id' => $deposit->credit_transaction_id,
            'rejection_reason' => $deposit->rejection_reason,
        ];
    }

    /**
     * @param  array<string, string|int|null>  $before
     */
    private function audit(
        User $staff,
        string $action,
        DepositRequest $deposit,
        array $before,
        string $reason,
        ?string $entityKey = null,
    ): void {
        AuditEvent::record(
            actor: $staff,
            action: $action,
            entityType: self::AUDIT_ENTITY_TYPE,
            entityId: null,
            before: $before,
            after: $this->auditState($deposit),
            reason: $reason,
            correlationId: $deposit->correlation_id,
            entityKey: $entityKey ?? $deposit->id,
        );
    }
}
