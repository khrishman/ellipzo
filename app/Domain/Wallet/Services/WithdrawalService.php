<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services;

use App\Domain\Notification\Services\Notifier;
use App\Domain\Risk\Enums\RiskFlagKind;
use App\Domain\Risk\Services\RiskFlagService;
use App\Domain\Shared\Exceptions\MoneyExceptionInterface;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Data\PayoutMethod;
use App\Domain\Wallet\Data\PostLedgerEntryCommand;
use App\Domain\Wallet\Data\PostLedgerTransactionCommand;
use App\Domain\Wallet\Data\WithdrawalLimits;
use App\Domain\Wallet\Enums\LedgerEntryType;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Enums\PayoutMode;
use App\Domain\Wallet\Enums\RelatedEntityType;
use App\Domain\Wallet\Enums\WithdrawalErrorCode;
use App\Domain\Wallet\Enums\WithdrawalStatus;
use App\Domain\Wallet\Exceptions\InsufficientBalanceException;
use App\Domain\Wallet\Exceptions\WithdrawalException;
use App\Domain\Wallet\Models\LedgerTransaction;
use App\Domain\Wallet\Models\PayoutAccount;
use App\Domain\Wallet\Models\WalletAccount;
use App\Domain\Wallet\Models\WithdrawalRequest;
use App\Enums\EligibilityStatus;
use App\Models\AuditEvent;
use App\Models\User;
use App\Support\CountryCapabilityResolver;
use App\Support\EligibilityAssessor;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only path by which money leaves a user's earning balance.
 *
 * Every step is one database transaction that locks the withdrawal row
 * (and, on request, the user's earning_available account) before reading
 * anything it decides on, and moves money only through
 * LedgerPostingEngine::post():
 *
 *   request  -> withdrawal_hold        earning_available -> earning_held
 *   paid     -> withdrawal_settlement  earning_held -> provider clearing (payout-<method>)
 *                                      (and the method's fee, if any, -> platform_fee)
 *   reject / cancel -> withdrawal_release  earning_held -> earning_available
 *
 * So "locked" is the earning_held balance and "paid" is the sum of paid
 * requests. Each ledger transaction's business reference is derived from
 * the withdrawal id, so a step can never be posted twice for one request.
 */
final class WithdrawalService
{
    public const string PERMISSION_REVIEW = 'withdrawals.review';

    public const string PERMISSION_PROCESS = 'withdrawals.approve';

    private const string AUDIT_ENTITY_TYPE = 'withdrawal_request';

    /**
     * Shown to the user when a fraud flag pauses their withdrawal. It says
     * nothing about which check matched, on purpose.
     */
    public const string ACCOUNT_REVIEW_REASON = 'Our team is checking your account before this can be paid.';

    public function __construct(
        private readonly LedgerPostingEngine $ledgerPostingEngine,
        private readonly WalletAccountProvisioner $walletAccountProvisioner,
        private readonly PayoutMethodRegistry $payoutMethods,
        private readonly EligibilityAssessor $eligibilityAssessor,
        private readonly CountryCapabilityResolver $countryCapabilityResolver,
        private readonly PayoutAccountFingerprint $fingerprint,
        private readonly Notifier $notifier,
        private readonly DepositMethodRegistry $depositMethods,
        private readonly RiskFlagService $riskFlags,
    ) {}

    // ---------------------------------------------------------------
    // User actions
    // ---------------------------------------------------------------

    public function request(User $user, string $methodKey, string $destination, string $amount): WithdrawalRequest
    {
        $method = $this->payoutMethods->find($methodKey);

        if ($method === null || ! $method->enabled) {
            throw WithdrawalException::because(WithdrawalErrorCode::UnknownMethod);
        }

        $normalised = $method->normaliseDestination($destination);

        if ($normalised === null) {
            throw WithdrawalException::because(WithdrawalErrorCode::InvalidDestination);
        }

        $destination = $normalised;

        // Paying out to one of Ellipzo's own deposit addresses would only
        // move money in a circle (or hide where it went).
        if ($method->network !== null && $this->depositMethods->isOwnAddress($method->network, $destination)) {
            throw WithdrawalException::because(WithdrawalErrorCode::OwnDepositAddress);
        }

        $money = $this->parseAmount($amount);
        $limits = WithdrawalLimits::fromConfig();

        if ($money->isLessThan($limits->minimum) || ($method->minimum !== null && $money->isLessThan($method->minimum))) {
            throw WithdrawalException::because(WithdrawalErrorCode::BelowMinimum);
        }

        $fee = $method->feeFor($money);

        // At least one cent has to reach the user after the fee.
        if ($money->subtract($fee)->atomic() < 10_000) {
            throw WithdrawalException::because(WithdrawalErrorCode::BelowMinimum);
        }

        if ($money->isGreaterThan($limits->maximumPerRequest)) {
            throw WithdrawalException::because(WithdrawalErrorCode::AboveMaximum);
        }

        $this->assertUserCanWithdraw($user);

        if (! $method->availableIn($user->profile?->country_code)) {
            throw WithdrawalException::because(WithdrawalErrorCode::MethodNotInCountry);
        }

        return DB::transaction(function () use ($user, $method, $destination, $money, $fee, $limits): WithdrawalRequest {
            return WithdrawalWriteContext::run(function () use ($user, $method, $destination, $money, $fee, $limits): WithdrawalRequest {
                $accounts = $this->walletAccountProvisioner->provisionUserAccountsWithinTransaction($user);

                // Serialises every withdrawal decision for this user: the
                // open-request check and the rolling limit sums below are
                // read only after this lock is held.
                WalletAccount::query()->whereKey($accounts->earningAvailable->id)->lockForUpdate()->first();

                if ($this->openRequestFor($user) !== null) {
                    throw WithdrawalException::because(WithdrawalErrorCode::OpenWithdrawalExists);
                }

                $now = Carbon::now();

                if ($this->requestedSince($user, $now->copy()->subDay())->add($money)->isGreaterThan($limits->daily)) {
                    throw WithdrawalException::because(WithdrawalErrorCode::DailyLimitReached);
                }

                if ($this->requestedSince($user, $now->copy()->subDays(30))->add($money)->isGreaterThan($limits->rolling30Days)) {
                    throw WithdrawalException::because(WithdrawalErrorCode::MonthlyLimitReached);
                }

                $withdrawal = new WithdrawalRequest;
                $withdrawal->user_id = $user->id;
                $withdrawal->payout_method = $method->key;
                $withdrawal->payout_mode = $method->mode;
                $withdrawal->destination = $destination;
                $withdrawal->amount_atomic = $money->atomic();
                $withdrawal->fee_atomic = $fee->atomic();
                $withdrawal->payout_network = $method->network?->value;
                $withdrawal->currency_code = Currency::USD;
                $withdrawal->status = WithdrawalStatus::Pending;
                $withdrawal->correlation_id = (string) Str::uuid();

                try {
                    $withdrawal->save();
                } catch (UniqueConstraintViolationException $exception) {
                    throw WithdrawalException::because(WithdrawalErrorCode::OpenWithdrawalExists, $exception);
                }

                try {
                    $hold = $this->post(
                        LedgerTransactionType::WithdrawalHold,
                        $withdrawal,
                        "Withdrawal requested to {$method->label}",
                        $user,
                        debitAccountId: $accounts->earningAvailable->id,
                        creditAccountId: $accounts->earningHeld->id,
                    );
                } catch (InsufficientBalanceException $exception) {
                    throw WithdrawalException::because(WithdrawalErrorCode::InsufficientBalance, $exception);
                }

                $withdrawal->hold_transaction_id = $hold->id;

                $sharedWith = $this->recordPayoutAccount($user, $method, $destination);

                if ($sharedWith !== []) {
                    // Listed on the staff Risk page too. Raised before the
                    // hold below so a configured account hold can't
                    // overwrite this more specific reason.
                    $this->riskFlags->raise(
                        $user,
                        RiskFlagKind::SharedPayoutAccount,
                        ['payout_method' => $method->label],
                        $sharedWith,
                        array_map(fn (int $id): string => 'user:'.$id, $sharedWith),
                    );

                    $withdrawal->review_reason = self::sharedAccountReason($method, count($sharedWith));
                    $withdrawal->review_flagged_at = Carbon::now();
                    $withdrawal->review_cleared_by = null;
                    $withdrawal->review_cleared_at = null;
                    $this->holdOtherOpenWithdrawals($method, $destination, $sharedWith);
                } elseif ($this->riskFlags->hasOpenHold($user)) {
                    $withdrawal->review_reason = self::ACCOUNT_REVIEW_REASON;
                    $withdrawal->review_flagged_at = Carbon::now();
                }

                $withdrawal->save();

                $this->notifier->withdrawalRequested($withdrawal);

                return $withdrawal;
            });
        });
    }

    public function cancel(User $user, WithdrawalRequest $withdrawal): WithdrawalRequest
    {
        return $this->inLockedTransaction($withdrawal, function (WithdrawalRequest $locked) use ($user): WithdrawalRequest {
            if ($locked->user_id !== $user->id) {
                throw WithdrawalException::because(WithdrawalErrorCode::NotPermitted);
            }

            if ($locked->status !== WithdrawalStatus::Pending) {
                throw WithdrawalException::because(WithdrawalErrorCode::InvalidState);
            }

            $release = $this->postRelease($locked, $user, 'Withdrawal cancelled');

            $locked->status = WithdrawalStatus::Cancelled;
            $locked->cancelled_at = Carbon::now();
            $locked->release_transaction_id = $release->id;
            $locked->save();

            return $locked;
        });
    }

    // ---------------------------------------------------------------
    // Staff actions
    // ---------------------------------------------------------------

    /**
     * Takes a request off the shared queue so two staff members never pay
     * the same one. Claiming your own active claim again is a no-op; a
     * claim older than payouts.claim_timeout_minutes can be taken over.
     */
    public function claim(User $staff, WithdrawalRequest $withdrawal): WithdrawalRequest
    {
        $this->assertStaffCanProcess($staff);

        return $this->inLockedTransaction($withdrawal, function (WithdrawalRequest $locked) use ($staff): WithdrawalRequest {
            $this->assertNotOwnWithdrawal($staff, $locked);

            if ($locked->status === WithdrawalStatus::Processing) {
                if ($locked->claimed_by === $staff->id) {
                    return $locked;
                }

                if ($locked->isWithProvider()) {
                    throw WithdrawalException::because(WithdrawalErrorCode::WithProvider);
                }

                if (! $this->claimHasExpired($locked)) {
                    throw WithdrawalException::because(WithdrawalErrorCode::ClaimedByAnother);
                }
            } elseif ($locked->status !== WithdrawalStatus::Pending) {
                throw WithdrawalException::because(WithdrawalErrorCode::InvalidState);
            }

            $before = $this->auditState($locked);

            $locked->status = WithdrawalStatus::Processing;
            $locked->claimed_by = $staff->id;
            $locked->claimed_at = Carbon::now();
            $locked->save();

            // A request can be claimed more than once (a stale claim taken
            // over), and audit_events allows one row per entity key and
            // action, so each claim gets its own key.
            $this->audit(
                $staff,
                'withdrawal.claimed',
                $locked,
                $before,
                'Claimed for payout',
                entityKey: $locked->id.':claim:'.$staff->id.':'.$locked->claimed_at->getTimestampMs(),
            );

            return $locked;
        });
    }

    /**
     * Records a payout that a staff member has already sent by hand (or,
     * later, that a provider confirmed). The reference is the provider's
     * own transaction id and must be unique per payout method, so the
     * same transfer can never be used to close two requests.
     */
    public function markPaid(User $staff, WithdrawalRequest $withdrawal, string $reference, ?string $payoutAmount = null): WithdrawalRequest
    {
        $this->assertStaffCanProcess($staff);

        return $this->inLockedTransaction($withdrawal, function (WithdrawalRequest $locked) use ($staff, $reference, $payoutAmount): WithdrawalRequest {
            $this->assertNotOwnWithdrawal($staff, $locked);

            if ($locked->status !== WithdrawalStatus::Processing) {
                throw WithdrawalException::because(WithdrawalErrorCode::InvalidState);
            }

            if ($locked->claimed_by !== $staff->id) {
                throw WithdrawalException::because(WithdrawalErrorCode::ClaimedByAnother);
            }

            if ($locked->isHeldForReview()) {
                throw WithdrawalException::because(WithdrawalErrorCode::HeldForReview);
            }

            if ($locked->isWithProvider()) {
                throw WithdrawalException::because(WithdrawalErrorCode::WithProvider);
            }

            $method = $this->methodFor($locked);
            $normalisedReference = $method->normaliseReference($reference);

            if ($normalisedReference === null) {
                throw WithdrawalException::because($method->isCrypto() ? WithdrawalErrorCode::InvalidTransactionHash : WithdrawalErrorCode::InvalidReference);
            }

            $reference = $normalisedReference;
            $payoutMinor = $this->parsePayoutAmount($method, $payoutAmount);

            // For crypto a transaction hash is unique on its chain, so it is
            // checked across every method sharing the address format.
            $referenceTaken = WithdrawalRequest::query()
                ->whereIn('payout_method', $method->isCrypto() ? $this->payoutMethods->keysInScope($method->accountScope()) : [$locked->payout_method])
                ->where('external_reference', $reference)
                ->exists();

            if ($referenceTaken) {
                throw WithdrawalException::because(WithdrawalErrorCode::DuplicateReference);
            }

            $accounts = $this->walletAccountProvisioner->provisionUserAccountsWithinTransaction($locked->user()->firstOrFail());
            $clearing = $this->walletAccountProvisioner->providerClearingAccount($method->clearingAccountIdentifier());

            $before = $this->auditState($locked);

            $settlement = $this->postSettlement($locked, $method, $staff, $accounts->earningHeld->id, $clearing->id);

            $locked->status = WithdrawalStatus::Paid;
            $locked->settlement_transaction_id = $settlement->id;
            $locked->external_reference = $reference;
            $locked->payout_amount_minor = $payoutMinor;
            $locked->payout_currency = $payoutMinor !== null ? $method->payoutCurrency : null;
            $locked->payout_decimals = $payoutMinor !== null ? $method->payoutDecimals : null;
            $locked->processed_by = $staff->id;
            $locked->paid_at = Carbon::now();

            try {
                $locked->save();
            } catch (UniqueConstraintViolationException $exception) {
                throw WithdrawalException::because(WithdrawalErrorCode::DuplicateReference, $exception);
            }

            $this->audit($staff, 'withdrawal.paid', $locked, $before, 'Payout sent');

            $this->notifier->withdrawalPaid($locked);

            return $locked;
        });
    }

    /**
     * Records a payout the provider reports as finished, with its
     * transaction hash. Called only by ProviderPayoutService, with the
     * provider's answer already matched to this request (batch, payout id,
     * address, coin and amount). The staff member who sent and confirmed
     * the batch is recorded as the one who paid it.
     */
    public function markPaidFromProvider(WithdrawalRequest $withdrawal, string $hash, int $payoutMinor): WithdrawalRequest
    {
        return $this->inLockedTransaction($withdrawal, function (WithdrawalRequest $locked) use ($hash, $payoutMinor): WithdrawalRequest {
            if ($locked->status === WithdrawalStatus::Paid) {
                return $locked;
            }

            if ($locked->status !== WithdrawalStatus::Processing || ! $locked->isWithProvider() || $locked->claimed_by === null) {
                throw WithdrawalException::because(WithdrawalErrorCode::InvalidState);
            }

            if ($locked->isHeldForReview()) {
                throw WithdrawalException::because(WithdrawalErrorCode::HeldForReview);
            }

            $method = $this->methodFor($locked);
            $reference = $method->normaliseReference($hash);

            if ($reference === null) {
                throw WithdrawalException::because(WithdrawalErrorCode::InvalidTransactionHash);
            }

            $referenceTaken = WithdrawalRequest::query()
                ->whereIn('payout_method', $this->payoutMethods->keysInScope($method->accountScope()))
                ->whereKeyNot($locked->id)
                ->where('external_reference', $reference)
                ->exists();

            if ($referenceTaken) {
                throw WithdrawalException::because(WithdrawalErrorCode::DuplicateReference);
            }

            $sender = User::query()->findOrFail($locked->claimed_by);
            $accounts = $this->walletAccountProvisioner->provisionUserAccountsWithinTransaction($locked->user()->firstOrFail());
            $clearing = $this->walletAccountProvisioner->providerClearingAccount($method->clearingAccountIdentifier());

            $before = $this->auditState($locked);

            $settlement = $this->postSettlement($locked, $method, $sender, $accounts->earningHeld->id, $clearing->id);

            $locked->status = WithdrawalStatus::Paid;
            $locked->settlement_transaction_id = $settlement->id;
            $locked->external_reference = $reference;
            $locked->payout_amount_minor = $payoutMinor;
            $locked->payout_currency = $method->payoutCurrency;
            $locked->payout_decimals = $method->payoutDecimals;
            $locked->processed_by = $sender->id;
            $locked->paid_at = Carbon::now();
            $locked->provider_status = 'finished';
            $locked->provider_checked_at = Carbon::now();

            try {
                $locked->save();
            } catch (UniqueConstraintViolationException $exception) {
                throw WithdrawalException::because(WithdrawalErrorCode::DuplicateReference, $exception);
            }

            $this->audit($sender, 'withdrawal.paid', $locked, $before, 'Payout sent by '.$locked->provider.' and confirmed finished');

            $this->notifier->withdrawalPaid($locked);

            return $locked;
        });
    }

    /**
     * Returns the locked money to the user's available balance. The reason
     * is shown to the user, so it should say what they can do about it.
     */
    public function reject(User $staff, WithdrawalRequest $withdrawal, string $reason): WithdrawalRequest
    {
        $this->assertStaffCanProcess($staff);

        $reason = trim($reason);

        if ($reason === '' || strlen($reason) > 255 || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw WithdrawalException::because(WithdrawalErrorCode::InvalidReason);
        }

        return $this->inLockedTransaction($withdrawal, function (WithdrawalRequest $locked) use ($staff, $reason): WithdrawalRequest {
            $this->assertNotOwnWithdrawal($staff, $locked);

            if (! $locked->status->isOpen()) {
                throw WithdrawalException::because(WithdrawalErrorCode::InvalidState);
            }

            if ($locked->isWithProvider()) {
                throw WithdrawalException::because(WithdrawalErrorCode::WithProvider);
            }

            if ($locked->status === WithdrawalStatus::Processing
                && $locked->claimed_by !== $staff->id
                && ! $this->claimHasExpired($locked)
            ) {
                throw WithdrawalException::because(WithdrawalErrorCode::ClaimedByAnother);
            }

            $before = $this->auditState($locked);

            $release = $this->postRelease($locked, $staff, 'Withdrawal rejected');

            $locked->status = WithdrawalStatus::Rejected;
            $locked->release_transaction_id = $release->id;
            $locked->rejection_reason = $reason;
            $locked->processed_by = $staff->id;
            $locked->rejected_at = Carbon::now();
            $locked->save();

            $this->audit($staff, 'withdrawal.rejected', $locked, $before, $reason);

            $this->notifier->withdrawalRejected($locked);

            return $locked;
        });
    }

    /**
     * Lifts a review hold once staff have checked it (for example, two
     * family members who really do share one eSewa number). The note is
     * kept in the audit log. A new withdrawal to a shared account is held
     * again - a clear covers only this request.
     */
    public function clearReview(User $staff, WithdrawalRequest $withdrawal, string $note): WithdrawalRequest
    {
        $this->assertStaffCanProcess($staff);

        $note = trim($note);

        if ($note === '' || strlen($note) > 255 || preg_match('/[\x00-\x1F\x7F]/', $note) === 1) {
            throw WithdrawalException::because(WithdrawalErrorCode::InvalidReason);
        }

        return $this->inLockedTransaction($withdrawal, function (WithdrawalRequest $locked) use ($staff, $note): WithdrawalRequest {
            $this->assertNotOwnWithdrawal($staff, $locked);

            if (! $locked->status->isOpen()) {
                throw WithdrawalException::because(WithdrawalErrorCode::InvalidState);
            }

            if (! $locked->isHeldForReview()) {
                throw WithdrawalException::because(WithdrawalErrorCode::NotHeldForReview);
            }

            // A fraud-flag hold is lifted by reviewing the flags, so the
            // decision and its note live in one place.
            if ($locked->review_reason === self::ACCOUNT_REVIEW_REASON
                && $this->riskFlags->hasOpenHold($locked->user()->firstOrFail())
            ) {
                throw WithdrawalException::because(WithdrawalErrorCode::OpenRiskFlags);
            }

            $before = $this->auditState($locked);

            $locked->review_cleared_by = $staff->id;
            $locked->review_cleared_at = Carbon::now();
            $locked->save();

            $this->audit(
                $staff,
                'withdrawal.review_cleared',
                $locked,
                $before,
                $note,
                entityKey: $locked->id.':review_cleared:'.$locked->review_cleared_at->getTimestampMs(),
            );

            return $locked;
        });
    }

    // ---------------------------------------------------------------
    // Fraud-flag holds (called by RiskFlagService)
    // ---------------------------------------------------------------

    /**
     * Pauses the user's open withdrawal because a fraud flag that holds
     * withdrawals was raised. A withdrawal already held (for a shared
     * payout account, say) keeps its more specific reason.
     */
    public function holdForAccountReview(User $user): void
    {
        DB::transaction(function () use ($user): void {
            WithdrawalWriteContext::run(function () use ($user): void {
                $open = WithdrawalRequest::query()
                    ->where('user_id', $user->id)
                    ->whereIn('status', [WithdrawalStatus::Pending->value, WithdrawalStatus::Processing->value])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($open as $withdrawal) {
                    if ($withdrawal->isHeldForReview()) {
                        continue;
                    }

                    $withdrawal->review_reason = self::ACCOUNT_REVIEW_REASON;
                    $withdrawal->review_flagged_at = Carbon::now();
                    $withdrawal->review_cleared_by = null;
                    $withdrawal->review_cleared_at = null;
                    $withdrawal->save();

                    $this->notifier->withdrawalHeld($withdrawal);
                }
            });
        });
    }

    /**
     * Lifts fraud-flag holds once staff have cleared the account's last
     * flag that holds withdrawals. Holds with any other reason stay.
     */
    public function releaseAccountReviewHold(User $staff, User $user, string $note): void
    {
        if ($staff->id === $user->id) {
            throw WithdrawalException::because(WithdrawalErrorCode::SelfProcessing);
        }

        DB::transaction(function () use ($staff, $user, $note): void {
            WithdrawalWriteContext::run(function () use ($staff, $user, $note): void {
                $held = WithdrawalRequest::query()
                    ->where('user_id', $user->id)
                    ->whereIn('status', [WithdrawalStatus::Pending->value, WithdrawalStatus::Processing->value])
                    ->where('review_reason', self::ACCOUNT_REVIEW_REASON)
                    ->whereNull('review_cleared_at')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($held as $withdrawal) {
                    $before = $this->auditState($withdrawal);

                    $withdrawal->review_cleared_by = $staff->id;
                    $withdrawal->review_cleared_at = Carbon::now();
                    $withdrawal->save();

                    $this->audit(
                        $staff,
                        'withdrawal.review_cleared',
                        $withdrawal,
                        $before,
                        mb_substr('Fraud flags cleared: '.$note, 0, 255),
                        entityKey: $withdrawal->id.':review_cleared:'.$withdrawal->review_cleared_at->getTimestampMs(),
                    );
                }
            });
        });
    }

    // ---------------------------------------------------------------
    // Reads
    // ---------------------------------------------------------------

    public function openRequestFor(User $user): ?WithdrawalRequest
    {
        return WithdrawalRequest::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [WithdrawalStatus::Pending->value, WithdrawalStatus::Processing->value])
            ->first();
    }

    public function paidTotalFor(User $user): Money
    {
        $sum = (int) WithdrawalRequest::query()
            ->where('user_id', $user->id)
            ->where('status', WithdrawalStatus::Paid->value)
            ->sum('amount_atomic');

        return Money::fromAtomic($sum, Currency::USD);
    }

    /**
     * Null when the user can request a withdrawal right now (ignoring
     * balance and limits), otherwise the reason they can't.
     */
    public function eligibilityProblem(User $user): ?WithdrawalErrorCode
    {
        try {
            $this->assertUserCanWithdraw($user);
        } catch (WithdrawalException $exception) {
            return $exception->reason;
        }

        return null;
    }

    public function claimHasExpired(WithdrawalRequest $withdrawal): bool
    {
        if ($withdrawal->claimed_at === null) {
            return true;
        }

        $timeout = max(1, (int) config('payouts.claim_timeout_minutes', 30));

        return $withdrawal->claimed_at->lte(Carbon::now()->subMinutes($timeout));
    }

    // ---------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------

    /**
     * Saves (or touches) this user's payout account and returns the ids of
     * every other user who has withdrawn to the same account with the same
     * method. Runs inside request()'s transaction.
     *
     * Honest limit: two users saving the same number at the very same
     * moment can each miss the other, because neither row is committed
     * yet. The second user's next withdrawal is still caught.
     *
     * @return list<int>
     */
    private function recordPayoutAccount(User $user, PayoutMethod $method, string $destination): array
    {
        $scope = $method->accountScope();
        $hash = $this->fingerprint->for($scope, $destination);

        $account = PayoutAccount::query()
            ->where('user_id', $user->id)
            ->where('method', $scope)
            ->where('account_hash', $hash)
            ->first();

        if ($account === null) {
            $account = new PayoutAccount;
            $account->user_id = $user->id;
            $account->method = $scope;
            $account->account_hash = $hash;
            $account->save();
        } else {
            $account->touch();
        }

        return PayoutAccount::query()
            ->where('method', $scope)
            ->where('account_hash', $hash)
            ->where('user_id', '!=', $user->id)
            ->distinct()
            ->orderBy('user_id')
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Another user's open withdrawal to the same account is held too, even
     * if staff cleared it before: there is now one more account sharing it.
     *
     * @param  list<int>  $userIds
     */
    private function holdOtherOpenWithdrawals(PayoutMethod $method, string $destination, array $userIds): void
    {
        $others = WithdrawalRequest::query()
            ->whereIn('user_id', $userIds)
            ->whereIn('payout_method', $this->payoutMethods->keysInScope($method->accountScope()))
            ->where('destination', $destination)
            ->whereIn('status', [WithdrawalStatus::Pending->value, WithdrawalStatus::Processing->value])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($others as $other) {
            // Already held and not yet cleared: the owner was told then.
            $alreadyHeld = $other->isHeldForReview();

            $other->review_reason = self::sharedAccountReason($method, count($userIds));
            $other->review_flagged_at = Carbon::now();
            $other->review_cleared_by = null;
            $other->review_cleared_at = null;
            $other->save();

            if (! $alreadyHeld) {
                $this->notifier->withdrawalHeld($other);
            }
        }
    }

    private static function sharedAccountReason(PayoutMethod $method, int $otherAccounts): string
    {
        $accounts = $otherAccounts === 1 ? '1 other Ellipzo account' : "{$otherAccounts} other Ellipzo accounts";

        if ($method->network !== null) {
            return "This wallet address is also used by {$accounts}.";
        }

        return "This {$method->label} account is also used by {$accounts}.";
    }

    private function assertUserCanWithdraw(User $user): void
    {
        if ($this->eligibilityAssessor->assess($user)->status !== EligibilityStatus::Eligible) {
            throw WithdrawalException::because(WithdrawalErrorCode::NotEligible);
        }

        $capabilities = $this->countryCapabilityResolver->resolve($user->profile?->country_code);

        if (! $capabilities->withdrawalsEnabled) {
            throw WithdrawalException::because(WithdrawalErrorCode::CountryNotEnabled);
        }
    }

    private function assertStaffCanProcess(User $staff): void
    {
        if (! $staff->exists || ! $staff->can(self::PERMISSION_PROCESS) || $staff->account_status->blocksProtectedRoutes()) {
            throw WithdrawalException::because(WithdrawalErrorCode::NotPermitted);
        }
    }

    private function assertNotOwnWithdrawal(User $staff, WithdrawalRequest $withdrawal): void
    {
        if ($withdrawal->user_id === $staff->id) {
            throw WithdrawalException::because(WithdrawalErrorCode::SelfProcessing);
        }
    }

    /**
     * @template T
     *
     * @param  callable(WithdrawalRequest): T  $callback
     * @return T
     */
    private function inLockedTransaction(WithdrawalRequest $withdrawal, callable $callback): mixed
    {
        return DB::transaction(function () use ($withdrawal, $callback) {
            return WithdrawalWriteContext::run(function () use ($withdrawal, $callback) {
                $locked = WithdrawalRequest::query()->whereKey($withdrawal->getKey())->lockForUpdate()->firstOrFail();

                return $callback($locked);
            });
        });
    }

    private function methodFor(WithdrawalRequest $withdrawal): PayoutMethod
    {
        $method = $this->payoutMethods->find($withdrawal->payout_method);

        if ($method === null) {
            // A method removed from config entirely (not just disabled)
            // while requests were still open - surfaces loudly rather
            // than guessing a clearing account.
            throw WithdrawalException::because(WithdrawalErrorCode::UnknownMethod);
        }

        return $method;
    }

    private function requestedSince(User $user, Carbon $since): Money
    {
        $sum = (int) WithdrawalRequest::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [
                WithdrawalStatus::Pending->value,
                WithdrawalStatus::Processing->value,
                WithdrawalStatus::Paid->value,
            ])
            ->where('created_at', '>=', $since)
            ->sum('amount_atomic');

        return Money::fromAtomic($sum, Currency::USD);
    }

    private function parseAmount(string $amount): Money
    {
        try {
            $money = Money::fromDecimalString(trim($amount), Currency::USD);
        } catch (MoneyExceptionInterface $exception) {
            throw WithdrawalException::because(WithdrawalErrorCode::InvalidAmount, $exception);
        }

        // Cents only: nobody can be paid a fraction of a cent.
        if (! $money->isPositive() || $money->atomic() % 10_000 !== 0) {
            throw WithdrawalException::because(WithdrawalErrorCode::InvalidAmount);
        }

        return $money;
    }

    /**
     * The amount actually sent, in the method's payout currency's minor
     * unit (paisa for NPR). Required for manual methods so finance can
     * reconcile what left the eSewa/Khalti merchant wallet.
     */
    private function parsePayoutAmount(PayoutMethod $method, ?string $payoutAmount): ?int
    {
        $payoutAmount = $payoutAmount === null ? '' : trim($payoutAmount);

        if ($payoutAmount === '') {
            if ($method->mode === PayoutMode::Manual) {
                throw WithdrawalException::because(WithdrawalErrorCode::InvalidPayoutAmount);
            }

            return null;
        }

        $minor = self::payoutMinor($payoutAmount, $method->payoutDecimals);

        if ($minor === null) {
            throw WithdrawalException::because(WithdrawalErrorCode::InvalidPayoutAmount);
        }

        if ($minor <= 0) {
            throw WithdrawalException::because(WithdrawalErrorCode::InvalidPayoutAmount);
        }

        return $minor;
    }

    /**
     * "9.5" with 6 decimals -> 9500000. Null when it has more decimals
     * than the currency, or more than twelve whole digits.
     */
    public static function payoutMinor(string $amount, int $decimals): ?int
    {
        $amount = str_replace(',', '', trim($amount));
        $fraction = $decimals > 0 ? '(?:\.(\d{1,'.$decimals.'}))?' : '';

        if (preg_match('/^(0|[1-9]\d{0,11})'.$fraction.'$/', $amount, $matches) !== 1) {
            return null;
        }

        return ((int) $matches[1]) * (10 ** $decimals) + (int) str_pad($matches[2] ?? '', $decimals, '0');
    }

    /**
     * A recorded payout amount for display: 9500000 with 6 decimals ->
     * "9.50", 9512345 -> "9.512345".
     */
    public static function formatPayoutMinor(int $minor, int $decimals): string
    {
        if ($decimals === 0) {
            return (string) $minor;
        }

        $unit = 10 ** $decimals;
        $fraction = rtrim(str_pad((string) ($minor % $unit), $decimals, '0', STR_PAD_LEFT), '0');

        return intdiv($minor, $unit).'.'.str_pad($fraction, 2, '0');
    }

    /**
     * earning_held -> provider clearing for what is sent, and the
     * method's fee (snapshotted on the request) to platform_fee.
     */
    private function postSettlement(WithdrawalRequest $withdrawal, PayoutMethod $method, User $staff, string $heldAccountId, string $clearingAccountId): LedgerTransaction
    {
        $amount = $withdrawal->amount();
        $fee = $withdrawal->fee();
        $sent = $amount->subtract($fee);

        $entries = [
            new PostLedgerEntryCommand($heldAccountId, LedgerEntryType::Debit, $amount),
            new PostLedgerEntryCommand($clearingAccountId, LedgerEntryType::Credit, $sent),
        ];

        if ($fee->isPositive()) {
            $entries[] = new PostLedgerEntryCommand($this->walletAccountProvisioner->platformFeeAccount()->id, LedgerEntryType::Credit, $fee);
        }

        $type = LedgerTransactionType::WithdrawalSettlement;

        return $this->ledgerPostingEngine->post(new PostLedgerTransactionCommand(
            type: $type,
            businessReference: $type->value.':'.$withdrawal->id,
            correlationId: $withdrawal->correlation_id,
            description: "Withdrawal paid to {$method->label}",
            actor: $staff,
            relatedEntityType: RelatedEntityType::WithdrawalRequest,
            relatedEntityId: $withdrawal->id,
            entries: $entries,
        ))->transaction;
    }

    private function postRelease(WithdrawalRequest $withdrawal, User $actor, string $description): LedgerTransaction
    {
        $accounts = $this->walletAccountProvisioner->provisionUserAccountsWithinTransaction($withdrawal->user()->firstOrFail());

        return $this->post(
            LedgerTransactionType::WithdrawalRelease,
            $withdrawal,
            $description,
            $actor,
            debitAccountId: $accounts->earningHeld->id,
            creditAccountId: $accounts->earningAvailable->id,
        );
    }

    private function post(
        LedgerTransactionType $type,
        WithdrawalRequest $withdrawal,
        string $description,
        User $actor,
        string $debitAccountId,
        string $creditAccountId,
    ): LedgerTransaction {
        $amount = $withdrawal->amount();

        $posted = $this->ledgerPostingEngine->post(new PostLedgerTransactionCommand(
            type: $type,
            businessReference: $type->value.':'.$withdrawal->id,
            correlationId: $withdrawal->correlation_id,
            description: $description,
            actor: $actor,
            relatedEntityType: RelatedEntityType::WithdrawalRequest,
            relatedEntityId: $withdrawal->id,
            entries: [
                new PostLedgerEntryCommand($debitAccountId, LedgerEntryType::Debit, $amount),
                new PostLedgerEntryCommand($creditAccountId, LedgerEntryType::Credit, $amount),
            ],
        ));

        return $posted->transaction;
    }

    /**
     * @return array<string, string|int|null>
     */
    private function auditState(WithdrawalRequest $withdrawal): array
    {
        return [
            'status' => $withdrawal->status->value,
            'claimed_by' => $withdrawal->claimed_by,
            'external_reference' => $withdrawal->external_reference,
            'payout_amount_minor' => $withdrawal->payout_amount_minor,
            'payout_currency' => $withdrawal->payout_currency,
            'review_reason' => $withdrawal->review_reason,
            'review_cleared_by' => $withdrawal->review_cleared_by,
        ];
    }

    /**
     * @param  array<string, string|int|null>  $before
     */
    private function audit(
        User $staff,
        string $action,
        WithdrawalRequest $withdrawal,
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
            after: $this->auditState($withdrawal),
            reason: $reason,
            correlationId: $withdrawal->correlation_id,
            entityKey: $entityKey ?? $withdrawal->id,
        );
    }
}
