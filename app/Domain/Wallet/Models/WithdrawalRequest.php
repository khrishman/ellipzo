<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Models;

use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Enums\PayoutMode;
use App\Domain\Wallet\Enums\WithdrawalStatus;
use App\Domain\Wallet\Exceptions\LedgerInvariantViolationException;
use App\Domain\Wallet\Services\WithdrawalWriteContext;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A user's request to take money out of earning_available. WithdrawalService
 * is the only intended write path - the creating()/updating() guards
 * below enforce that at the model layer, the same way ReversalRequest
 * does. Rows are never deleted.
 */
#[Fillable([])]
class WithdrawalRequest extends Model
{
    use HasUlids;

    private const array IMMUTABLE_FIELDS = [
        'user_id',
        'payout_method',
        'payout_mode',
        'destination',
        'amount_atomic',
        'fee_atomic',
        'payout_network',
        'currency_code',
        'hold_transaction_id',
        'correlation_id',
        'created_at',
    ];

    private const array ALLOWED_TRANSITIONS = [
        'pending' => ['processing', 'rejected', 'cancelled'],
        'processing' => ['paid', 'rejected'],
        'paid' => [],
        'rejected' => [],
        'cancelled' => [],
    ];

    protected function casts(): array
    {
        return [
            'status' => WithdrawalStatus::class,
            'payout_mode' => PayoutMode::class,
            'currency_code' => Currency::class,
            'amount_atomic' => 'integer',
            'payout_amount_minor' => 'integer',
            'payout_decimals' => 'integer',
            'fee_atomic' => 'integer',
            'open_flag' => 'integer',
            'claimed_at' => 'datetime',
            'paid_at' => 'datetime',
            'rejected_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'review_flagged_at' => 'datetime',
            'review_cleared_at' => 'datetime',
            'provider_sent_at' => 'datetime',
            'provider_verified_at' => 'datetime',
            'provider_checked_at' => 'datetime',
        ];
    }

    /**
     * Sent to a payout provider and not back with staff: a manual payment,
     * rejection or provider send must wait until the provider answers or
     * staff move it back to manual.
     */
    public function isWithProvider(): bool
    {
        return $this->provider !== null;
    }

    public function amount(): Money
    {
        return Money::fromAtomic($this->amount_atomic, Currency::USD);
    }

    /**
     * The method's fee kept from this withdrawal, fixed when it was
     * requested. The user is sent amount() minus this.
     */
    public function fee(): Money
    {
        return Money::fromAtomic((int) ($this->fee_atomic ?? 0), Currency::USD);
    }

    public function amountToSend(): Money
    {
        return $this->amount()->subtract($this->fee());
    }

    /**
     * Flagged for review (for example a payout account shared with another
     * user) and not yet cleared by staff. A held withdrawal cannot be paid.
     */
    public function isHeldForReview(): bool
    {
        return $this->review_reason !== null && $this->review_cleared_at === null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function claimer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'claimed_by');
    }

    public function processor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function reviewClearer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'review_cleared_by');
    }

    protected static function booted(): void
    {
        static::creating(function (WithdrawalRequest $model): void {
            if (! WithdrawalWriteContext::isActive()) {
                throw new LedgerInvariantViolationException('Withdrawal requests can only be created through WithdrawalService.');
            }

            if ($model->status !== WithdrawalStatus::Pending) {
                throw new LedgerInvariantViolationException('A new withdrawal request must start as pending.');
            }
        });

        static::updating(function (WithdrawalRequest $model): void {
            if (! WithdrawalWriteContext::isActive()) {
                throw new LedgerInvariantViolationException('Withdrawal requests can only be updated through WithdrawalService.');
            }

            $dirty = array_keys($model->getDirty());

            foreach ($dirty as $field) {
                // hold_transaction_id is written exactly once, right after
                // creation, inside the same transaction.
                if ($field === 'hold_transaction_id' && $model->getOriginal('hold_transaction_id') === null) {
                    continue;
                }

                if (in_array($field, self::IMMUTABLE_FIELDS, true)) {
                    throw new LedgerInvariantViolationException('This field on a withdrawal request cannot be changed.');
                }
            }

            if (in_array('status', $dirty, true)) {
                $from = $model->getOriginal('status');
                $allowed = self::ALLOWED_TRANSITIONS[$from->value] ?? [];

                if (! in_array($model->status->value, $allowed, true)) {
                    throw new LedgerInvariantViolationException('This withdrawal status change is not permitted.');
                }
            }

            self::assertStateConsistency($model);
        });

        static::deleting(function (): void {
            throw new LogicException('Withdrawal requests cannot be deleted.');
        });
    }

    private static function assertStateConsistency(WithdrawalRequest $model): void
    {
        $fail = fn (string $message) => throw new LedgerInvariantViolationException($message);

        if ($model->hold_transaction_id === null) {
            $fail('A withdrawal request must be linked to its hold transaction.');
        }

        if ($model->provider !== null && $model->status !== WithdrawalStatus::Processing && $model->status !== WithdrawalStatus::Paid) {
            $fail('Only a withdrawal being paid can be with a payout provider.');
        }

        match ($model->status) {
            WithdrawalStatus::Pending => $model->settlement_transaction_id !== null || $model->release_transaction_id !== null
                ? $fail('A pending withdrawal cannot be settled or released.') : null,
            WithdrawalStatus::Processing => $model->claimed_by === null || $model->claimed_at === null
                ? $fail('A processing withdrawal must record who claimed it.') : null,
            WithdrawalStatus::Paid => $model->isHeldForReview() || $model->settlement_transaction_id === null || $model->external_reference === null
                || $model->paid_at === null || $model->processed_by === null || $model->release_transaction_id !== null
                ? $fail('A paid withdrawal must carry its settlement, reference and processor.') : null,
            WithdrawalStatus::Rejected => $model->release_transaction_id === null || $model->rejection_reason === null
                || $model->rejected_at === null || $model->processed_by === null || $model->settlement_transaction_id !== null
                ? $fail('A rejected withdrawal must carry its release transaction and reason.') : null,
            WithdrawalStatus::Cancelled => $model->release_transaction_id === null || $model->cancelled_at === null
                || $model->settlement_transaction_id !== null
                ? $fail('A cancelled withdrawal must carry its release transaction.') : null,
        };
    }
}
