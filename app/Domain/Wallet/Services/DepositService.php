<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services;

use App\Domain\Notification\Services\Notifier;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Data\DepositGatewayResult;
use App\Domain\Wallet\Data\DepositLimits;
use App\Domain\Wallet\Data\DepositMethod;
use App\Domain\Wallet\Data\GatewayStart;
use App\Domain\Wallet\Data\PostLedgerEntryCommand;
use App\Domain\Wallet\Data\PostLedgerTransactionCommand;
use App\Domain\Wallet\Enums\DepositErrorCode;
use App\Domain\Wallet\Enums\DepositMode;
use App\Domain\Wallet\Enums\DepositStatus;
use App\Domain\Wallet\Enums\GatewayOutcome;
use App\Domain\Wallet\Enums\LedgerEntryType;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Enums\RelatedEntityType;
use App\Domain\Wallet\Exceptions\DepositException;
use App\Domain\Wallet\Exceptions\GatewayException;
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
 * Manual deposits (eSewa, Khalti and crypto): the advertiser pays
 * Ellipzo's wallet and sends a request with the wallet's transaction ID.
 * Finance staff claim it, find the payment in the merchant wallet, and
 * approve it with the amount that really arrived and an NPR-per-USD rate,
 * or reject it with a reason the advertiser can read. For crypto the
 * advertiser sends USDT or USDC to Ellipzo's wallet address and gives the
 * transaction hash; staff check it on a block explorer, and a USD-pegged
 * coin is credited one USD per coin.
 *
 * Online deposits (eSewa ePay, Khalti web checkout, NOWPayments for
 * crypto): startOnline() opens a payment on the gateway's own page, or
 * for NOWPayments gives an address and amount to send. checkOnline() asks the gateway,
 * server to server, what happened - on the advertiser's return, from the
 * deposits:check-online schedule, or when staff press "Check with
 * provider". Only a confirmed payment of exactly the deposit's amount, with
 * a gateway transaction code never credited before, is credited by itself,
 * at the rate quoted before paying. Anything unclear goes to the staff
 * queue as a pending deposit, where it is approved or rejected like a
 * manual one.
 *
 * A credit is the only step that moves money, through one
 * LedgerPostingEngine::post() call:
 *
 *   approve / gateway confirmed -> deposit_credit   provider clearing (deposit-<method>) -> advertising_available
 *
 * Every step is one database transaction that locks the deposit row (and,
 * on request, the advertiser's advertising_available account) before it
 * reads anything it decides on. The credit's business reference is derived
 * from the deposit id, so it can never be posted twice, and a unique index
 * on (deposit_method, reference_lock) means one wallet transaction ID can
 * be credited at most once. A gateway's transaction code is checked
 * against manual transaction IDs (and the other way round) while the
 * provider clearing account is locked, so one payment can't be credited
 * once online and again by hand.
 */
final class DepositService
{
    public const string PERMISSION_REVIEW = 'deposits.review';

    public const string PERMISSION_PROCESS = 'deposits.approve';

    private const string AUDIT_ENTITY_TYPE = 'deposit_request';

    private const array PROOF_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /**
     * The rate a USD-pegged coin (USDT, USDC) is credited at: one USD per
     * coin, as NPR-style "units per USD" so the same credit maths applies.
     */
    public const string PEGGED_RATE = '1.0000';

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

        if ($method === null || ! $method->acceptsManual()) {
            throw DepositException::because(DepositErrorCode::UnknownMethod);
        }

        $amountMinor = MinorAmount::parse($amount);

        if ($amountMinor === null) {
            throw DepositException::because(DepositErrorCode::InvalidAmount);
        }

        $limits = DepositLimits::forMethod($method);

        if ($amountMinor < $limits->minimumMinor) {
            throw DepositException::because(DepositErrorCode::BelowMinimum);
        }

        if ($amountMinor > $limits->maximumMinor) {
            throw DepositException::because(DepositErrorCode::AboveMaximum);
        }

        $normalisedReference = $method->normaliseReference($reference);

        if ($normalisedReference === null) {
            throw DepositException::because($method->network !== null ? DepositErrorCode::InvalidTransactionHash : DepositErrorCode::InvalidReference);
        }

        $reference = $normalisedReference;

        $this->assertUserCanDeposit($user);

        if (! $method->availableIn($user->profile?->country_code)) {
            throw DepositException::because(DepositErrorCode::MethodNotInCountry);
        }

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

                    // A crypto transaction hash is unique on its chain, so it
                    // is checked across every method of that address format.
                    $taken = DepositRequest::query()
                        ->whereIn('deposit_method', $method->network !== null ? $this->depositMethods->keysInFamily($method->network) : [$method->key])
                        ->where(fn ($query) => $query
                            ->where('reference_lock', $referenceKey)
                            ->orWhere('gateway_reference_key', $referenceKey))
                        ->exists();

                    if ($taken) {
                        throw DepositException::because(DepositErrorCode::DuplicateReference);
                    }

                    $deposit = new DepositRequest;
                    $deposit->user_id = $user->id;
                    $deposit->deposit_method = $method->key;
                    $deposit->deposit_mode = DepositMode::Manual;
                    $deposit->network = $method->network?->value;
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

    /**
     * Opens an online payment: records the deposit as awaiting_payment at
     * today's quoted rate, then asks the gateway for its payment page. The
     * deposit is written first so the gateway's return always finds it;
     * if the gateway can't start, it is marked failed and nothing else
     * happens.
     *
     * @return array{0: DepositRequest, 1: GatewayStart}
     */
    public function startOnline(User $user, string $methodKey, string $amount): array
    {
        $method = $this->depositMethods->find($methodKey);

        if ($method === null || ! $this->depositMethods->acceptsOnline($method)) {
            throw DepositException::because(DepositErrorCode::UnknownMethod);
        }

        $gateway = $this->depositMethods->gatewayFor($method);
        $rate = $this->depositMethods->quotedRateFor($method);

        if ($gateway === null || $rate === null) {
            throw DepositException::because(DepositErrorCode::UnknownMethod);
        }

        $amountMinor = MinorAmount::parse($amount);

        if ($amountMinor === null) {
            throw DepositException::because(DepositErrorCode::InvalidAmount);
        }

        // eSewa and Khalti take whole rupees online.
        if ($method->currency === 'NPR' && $amountMinor % 100 !== 0) {
            throw DepositException::because(DepositErrorCode::WholeRupeesOnly);
        }

        $limits = DepositLimits::forMethod($method);

        if ($amountMinor < $limits->minimumMinor) {
            throw DepositException::because(DepositErrorCode::BelowMinimum);
        }

        if ($amountMinor > $limits->maximumMinor) {
            throw DepositException::because(DepositErrorCode::AboveMaximum);
        }

        $this->assertUserCanDeposit($user);

        if (! $method->availableIn($user->profile?->country_code)) {
            throw DepositException::because(DepositErrorCode::MethodNotInCountry);
        }

        if ($method->card && app(DepositReturnService::class)->blocksCardFor($user)) {
            throw DepositException::because(DepositErrorCode::CardPaymentsClosed);
        }

        $deposit = DB::transaction(function () use ($user, $method, $amountMinor, $rate, $limits): DepositRequest {
            return DepositWriteContext::run(function () use ($user, $method, $amountMinor, $rate, $limits): DepositRequest {
                $accounts = $this->walletAccountProvisioner->provisionUserAccountsWithinTransaction($user);

                WalletAccount::query()->whereKey($accounts->advertisingAvailable->id)->lockForUpdate()->first();

                if ($this->openCountFor($user) >= $limits->maxOpenPerUser) {
                    throw DepositException::because(DepositErrorCode::TooManyOpen);
                }

                // Ellipzo's own order id, sent to the gateway as
                // transaction_uuid / purchase_order_id.
                $orderId = (string) Str::ulid();

                $deposit = new DepositRequest;
                $deposit->id = $orderId;
                $deposit->user_id = $user->id;
                $deposit->deposit_method = $method->key;
                $deposit->deposit_mode = DepositMode::Automatic;
                $deposit->network = $method->network?->value;
                $deposit->amount_minor = $amountMinor;
                $deposit->currency = $method->currency;
                $deposit->external_reference = $orderId;
                $deposit->reference_key = self::referenceKey($orderId);
                $deposit->status = DepositStatus::AwaitingPayment;
                $deposit->quoted_rate = $rate;
                $deposit->payment_expires_at = Carbon::now()->addMinutes(max(1, (int) config('deposits.online.expires_minutes', 60)));
                $deposit->correlation_id = (string) Str::uuid();
                $deposit->save();

                return $deposit;
            });
        });

        try {
            $start = $gateway->start(
                $deposit,
                route('deposits.online.return', ['deposit' => $deposit->id, 'outcome' => 'success']),
                route('deposits.online.return', ['deposit' => $deposit->id, 'outcome' => 'failure']),
            );
        } catch (GatewayException $exception) {
            report($exception);

            $this->inLockedTransaction($deposit, function (DepositRequest $locked): void {
                $locked->status = DepositStatus::Failed;
                $locked->failed_at = Carbon::now();
                $locked->gateway_status = 'Not started';
                $locked->save();
            });

            throw DepositException::because(DepositErrorCode::GatewayUnavailable, $exception);
        }

        if ($start->token !== null || $start->expiresAt !== null || $start->isAddress()) {
            $deposit = $this->inLockedTransaction($deposit, function (DepositRequest $locked) use ($start): DepositRequest {
                if ($start->token !== null) {
                    $locked->gateway_token = $start->token;
                }

                if ($start->isAddress()) {
                    $locked->gateway_pay_address = $start->payAddress;
                    $locked->gateway_pay_amount = $start->payAmount;
                }

                if ($start->expiresAt !== null) {
                    $locked->payment_expires_at = Carbon::instance($start->expiresAt);
                }

                $locked->save();

                return $locked;
            });
        }

        return [$deposit, $start];
    }

    /**
     * The gateway's payment form again, for an advertiser who left the
     * redirect page before it sent them on. Only for the advertiser's own
     * deposit, still awaiting payment and inside its payment window, and
     * only for gateways paid by a posted form (eSewa) - rebuilding the
     * form changes nothing at the gateway.
     */
    public function paymentForm(User $user, DepositRequest $deposit): ?GatewayStart
    {
        if ($deposit->user_id !== $user->id
            || ! $deposit->isOnline()
            || $deposit->status !== DepositStatus::AwaitingPayment
            || $deposit->payment_expires_at === null
            || $deposit->payment_expires_at->lte(Carbon::now())
            || $deposit->gateway_token !== null
        ) {
            return null;
        }

        $method = $this->depositMethods->find($deposit->deposit_method);
        $gateway = $method !== null ? $this->depositMethods->gatewayFor($method) : null;

        if ($gateway === null || ! $gateway->isReady()) {
            return null;
        }

        try {
            $start = $gateway->start(
                $deposit,
                route('deposits.online.return', ['deposit' => $deposit->id, 'outcome' => 'success']),
                route('deposits.online.return', ['deposit' => $deposit->id, 'outcome' => 'failure']),
            );
        } catch (GatewayException $exception) {
            report($exception);

            return null;
        }

        return $start->isForm() ? $start : null;
    }

    /**
     * Asks the gateway what happened to an online deposit and acts on the
     * answer. Safe to call any number of times, from anywhere: the gateway
     * is asked outside the database transaction, then the answer is
     * applied with the deposit row locked, and a deposit is credited at
     * most once. $staff is set when a staff member asked for the check.
     */
    public function checkOnline(DepositRequest $deposit, ?User $staff = null): DepositRequest
    {
        if ($staff !== null) {
            $this->assertStaffCanProcess($staff);

            // A staff member asking about their own payment is just the
            // advertiser asking: the gateway decides, and they aren't
            // recorded as the one who processed it.
            if ($staff->id === $deposit->user_id) {
                $staff = null;
            }
        }

        if (! $deposit->isOnline() || ! self::canChangeFromGateway($deposit->status)) {
            return $deposit;
        }

        $method = $this->methodFor($deposit);
        $gateway = $this->depositMethods->gatewayFor($method);

        if ($gateway === null) {
            return $deposit;
        }

        $result = $gateway->check($deposit);

        return $this->inLockedTransaction($deposit, fn (DepositRequest $locked): DepositRequest => $this->applyGatewayResult($locked, $method, $result, $staff));
    }

    /**
     * The scheduled pass (deposits:check-online): asks again about online
     * deposits still awaiting payment that haven't been checked recently.
     * Returns how many were checked.
     */
    public function checkDueOnline(int $limit = 100): int
    {
        $recheck = max(1, (int) config('deposits.online.recheck_minutes', 5));
        $cutoff = Carbon::now()->subMinutes($recheck);

        $due = DepositRequest::query()
            ->where('deposit_mode', DepositMode::Automatic->value)
            ->where('status', DepositStatus::AwaitingPayment->value)
            ->where(fn ($query) => $query->whereNull('gateway_checked_at')->orWhere('gateway_checked_at', '<=', $cutoff))
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();

        foreach ($due as $deposit) {
            try {
                $this->checkOnline($deposit);
            } catch (Throwable $exception) {
                // One bad deposit must not stop the others being checked.
                report($exception);
            }
        }

        return $due->count();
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

        // A USD-pegged coin is always one USD per coin. Otherwise an
        // online deposit handed to staff keeps the rate the advertiser was
        // quoted unless staff type another.
        [$rateString, $rateE4, $rateSource] = $this->depositMethods->find($deposit->deposit_method)?->usdPegged === true
            ? [self::PEGGED_RATE, 10_000, 'pegged']
            : $this->resolveRate($rate, $deposit->quoted_rate);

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
            $clearing = $this->lockedClearingAccount($method);

            // A manual transaction ID that a gateway already credited.
            if (! $locked->isOnline() && $this->gatewayReferenceCredited($method, $locked->reference_key, $locked->id)) {
                throw DepositException::because(DepositErrorCode::DuplicateReference);
            }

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

            $this->audit($staff, 'deposit.approved', $locked, $before, $locked->isOnline() ? 'Online payment approved by staff' : 'Payment found in the merchant wallet');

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

            // An online deposit still with the gateway can't be rejected:
            // the advertiser may be paying right now. It fails by itself
            // when the gateway says so, or comes to the queue.
            if ($locked->status !== DepositStatus::Pending && $locked->status !== DepositStatus::Processing) {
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
            ->whereIn('status', DepositStatus::openValues())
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
        return $this->depositMethods->quotedRate();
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
    private function resolveRate(?string $rate, ?string $quoted = null): array
    {
        $rate = $rate === null ? '' : trim($rate);

        if ($rate !== '') {
            $parsed = self::parseRate($rate);

            if ($parsed === null) {
                throw DepositException::because(DepositErrorCode::InvalidRate);
            }

            return [$parsed[0], $parsed[1], 'staff'];
        }

        if ($quoted !== null && ($parsed = self::parseRate($quoted)) !== null) {
            return [$parsed[0], $parsed[1], 'quoted'];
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
    public static function parseRate(string $rate): ?array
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

    private static function canChangeFromGateway(DepositStatus $status): bool
    {
        return in_array($status, [DepositStatus::AwaitingPayment, DepositStatus::Failed, DepositStatus::Pending, DepositStatus::Processing], true);
    }

    /**
     * Applies one gateway answer to a locked online deposit.
     */
    private function applyGatewayResult(DepositRequest $locked, DepositMethod $method, DepositGatewayResult $result, ?User $staff): DepositRequest
    {
        if (! $locked->isOnline() || ! self::canChangeFromGateway($locked->status)) {
            return $locked;
        }

        $locked->gateway_status = $result->providerStatus ?? $locked->gateway_status;
        $locked->gateway_checked_at = Carbon::now();
        $locked->gateway_check_count = $locked->gateway_check_count + 1;

        match ($result->outcome) {
            GatewayOutcome::Paid => $this->creditFromGateway($locked, $method, $result, $staff),
            GatewayOutcome::Failed => $locked->status === DepositStatus::AwaitingPayment ? $this->markFailed($locked) : $locked->save(),
            GatewayOutcome::NeedsReview => $this->handToStaff($locked, 'The provider reports this payment as '.($result->providerStatus ?? 'unclear').'.'),
            GatewayOutcome::Waiting, GatewayOutcome::Unknown => $this->reviewDue($locked)
                ? $this->handToStaff($locked, 'The provider had not confirmed this payment after '.self::reviewAfterHours().' hours.')
                : $locked->save(),
        };

        return $locked;
    }

    private function creditFromGateway(DepositRequest $locked, DepositMethod $method, DepositGatewayResult $result, ?User $staff): void
    {
        $label = $method->label;

        if ($result->amountMinor !== $locked->amount_minor || $result->reference === null) {
            $paid = $result->amountMinor !== null ? $locked->currency.' '.MinorAmount::format($result->amountMinor) : 'an unknown amount';
            $this->handToStaff($locked, "{$label} confirmed a payment of {$paid}, which is not the amount of this deposit.");

            return;
        }

        $rateSource = $method->usdPegged ? 'pegged' : ($locked->quoted_rate !== null ? 'quoted' : 'configured');
        $parsedRate = self::parseRate($method->usdPegged ? self::PEGGED_RATE : ($locked->quoted_rate ?? (string) $this->depositMethods->quotedRate()));

        if ($parsedRate === null) {
            $this->handToStaff($locked, 'No exchange rate was set when this payment was confirmed.');

            return;
        }

        [$rateString, $rateE4] = $parsedRate;
        $credit = self::creditFor($result->amountMinor, $rateE4);

        if ($credit->atomic() < 10_000) {
            $this->handToStaff($locked, 'At the quoted rate this payment is worth less than 0.01 USD.');

            return;
        }

        $accounts = $this->walletAccountProvisioner->provisionUserAccountsWithinTransaction($locked->user()->firstOrFail());
        $clearing = $this->lockedClearingAccount($method);
        $referenceKey = self::referenceKey($result->reference);

        // Checked with the clearing account locked, the same lock a
        // manual approval takes, so the code can't be credited twice.
        if ($this->transactionCodeTaken($method, $referenceKey, $locked->id)) {
            $this->handToStaff($locked, "{$label} transaction {$result->reference} was already used for another deposit.");

            return;
        }

        $before = $this->auditState($locked);

        $posted = $this->ledgerPostingEngine->post(new PostLedgerTransactionCommand(
            type: LedgerTransactionType::DepositCredit,
            businessReference: LedgerTransactionType::DepositCredit->value.':'.$locked->id,
            correlationId: $locked->correlation_id,
            description: "Online deposit by {$label}",
            actor: $staff,
            relatedEntityType: RelatedEntityType::DepositIntent,
            relatedEntityId: $locked->id,
            entries: [
                new PostLedgerEntryCommand($clearing->id, LedgerEntryType::Debit, $credit),
                new PostLedgerEntryCommand($accounts->advertisingAvailable->id, LedgerEntryType::Credit, $credit),
            ],
        ));

        $locked->status = DepositStatus::Approved;
        $locked->gateway_transaction_id = $result->reference;
        $locked->gateway_reference_key = $referenceKey;
        $locked->received_amount_minor = $result->amountMinor;
        $locked->exchange_rate = $rateString;
        $locked->exchange_rate_source = $rateSource;
        $locked->credited_amount_atomic = $credit->atomic();
        $locked->credit_transaction_id = $posted->transaction->id;
        $locked->processed_by = $staff?->id;
        $locked->approved_at = Carbon::now();
        $locked->save();

        if ($staff !== null) {
            $this->audit($staff, 'deposit.approved', $locked, $before, 'Online payment confirmed by the provider on a staff check');
        }

        $this->notifier->depositApproved($locked);
    }

    private function markFailed(DepositRequest $locked): void
    {
        $locked->status = DepositStatus::Failed;
        $locked->failed_at = Carbon::now();
        $locked->save();
    }

    /**
     * Puts an online deposit in the staff queue (or, if staff already
     * have it, just records why). Staff approve or reject it like a
     * manual deposit.
     */
    private function handToStaff(DepositRequest $locked, string $reason): void
    {
        $locked->review_reason = substr($reason, 0, 255);

        if ($locked->status === DepositStatus::AwaitingPayment || $locked->status === DepositStatus::Failed) {
            $locked->status = DepositStatus::Pending;
            $locked->save();
            $this->notifier->depositRequested($locked);

            return;
        }

        $locked->save();
    }

    private function reviewDue(DepositRequest $deposit): bool
    {
        return $deposit->status === DepositStatus::AwaitingPayment
            && $deposit->created_at !== null
            && $deposit->created_at->lte(Carbon::now()->subHours(self::reviewAfterHours()));
    }

    private static function reviewAfterHours(): int
    {
        return max(1, (int) config('deposits.online.review_after_hours', 24));
    }

    /**
     * The method's provider clearing account, locked. Every credit takes
     * this lock (after the deposit row's), so the duplicate checks across
     * manual and online deposits can't race each other.
     */
    private function lockedClearingAccount(DepositMethod $method): WalletAccount
    {
        $clearing = $this->walletAccountProvisioner->providerClearingAccount($method->clearingAccountIdentifier());

        return WalletAccount::query()->whereKey($clearing->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Whether a gateway transaction code was already credited online, or
     * is the transaction ID of a live or approved manual deposit.
     */
    private function transactionCodeTaken(DepositMethod $method, string $referenceKey, string $exceptId): bool
    {
        return DepositRequest::query()
            ->where('deposit_method', $method->key)
            ->whereKeyNot($exceptId)
            ->where(fn ($query) => $query
                ->where('gateway_reference_key', $referenceKey)
                ->orWhere(fn ($manual) => $manual
                    ->where('deposit_mode', DepositMode::Manual->value)
                    ->where('reference_lock', $referenceKey)))
            ->exists();
    }

    private function gatewayReferenceCredited(DepositMethod $method, string $referenceKey, string $exceptId): bool
    {
        return DepositRequest::query()
            ->where('deposit_method', $method->key)
            ->whereKeyNot($exceptId)
            ->where('gateway_reference_key', $referenceKey)
            ->exists();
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
