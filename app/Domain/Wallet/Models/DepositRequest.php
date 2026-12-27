<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Models;

use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Enums\DepositMode;
use App\Domain\Wallet\Enums\DepositStatus;
use App\Domain\Wallet\Exceptions\LedgerInvariantViolationException;
use App\Domain\Wallet\Services\DepositWriteContext;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * An advertiser's request to add money to advertising_available after
 * paying Ellipzo's wallet by hand. DepositService is the only intended
 * write path - the creating()/updating() guards below enforce that at the
 * model layer, the same way WithdrawalRequest does. Rows are never deleted.
 */
#[Fillable([])]
class DepositRequest extends Model
{
    use HasUlids;

    private const array IMMUTABLE_FIELDS = [
        'user_id',
        'deposit_method',
        'deposit_mode',
        'amount_minor',
        'currency',
        'external_reference',
        'reference_key',
        'proof_path',
        'correlation_id',
        'created_at',
    ];

    private const array ALLOWED_TRANSITIONS = [
        'pending' => ['processing', 'rejected', 'cancelled'],
        'processing' => ['approved', 'rejected'],
        'approved' => [],
        'rejected' => [],
        'cancelled' => [],
    ];

    protected function casts(): array
    {
        return [
            'status' => DepositStatus::class,
            'deposit_mode' => DepositMode::class,
            'amount_minor' => 'integer',
            'received_amount_minor' => 'integer',
            'credited_amount_atomic' => 'integer',
            'claimed_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function creditedAmount(): ?Money
    {
        return $this->credited_amount_atomic === null ? null : Money::fromAtomic($this->credited_amount_atomic, Currency::USD);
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

    protected static function booted(): void
    {
        static::creating(function (DepositRequest $model): void {
            if (! DepositWriteContext::isActive()) {
                throw new LedgerInvariantViolationException('Deposit requests can only be created through DepositService.');
            }

            if ($model->status !== DepositStatus::Pending) {
                throw new LedgerInvariantViolationException('A new deposit request must start as pending.');
            }
        });

        static::updating(function (DepositRequest $model): void {
            if (! DepositWriteContext::isActive()) {
                throw new LedgerInvariantViolationException('Deposit requests can only be updated through DepositService.');
            }

            foreach (array_keys($model->getDirty()) as $field) {
                if (in_array($field, self::IMMUTABLE_FIELDS, true)) {
                    throw new LedgerInvariantViolationException('This field on a deposit request cannot be changed.');
                }

                // The approval figures and credit link are written once.
                if (in_array($field, ['received_amount_minor', 'exchange_rate', 'exchange_rate_source', 'credited_amount_atomic', 'credit_transaction_id'], true)
                    && $model->getOriginal($field) !== null
                ) {
                    throw new LedgerInvariantViolationException('A recorded deposit credit cannot be changed.');
                }
            }

            if ($model->isDirty('status')) {
                $from = $model->getOriginal('status');
                $allowed = self::ALLOWED_TRANSITIONS[$from->value] ?? [];

                if (! in_array($model->status->value, $allowed, true)) {
                    throw new LedgerInvariantViolationException('This deposit status change is not permitted.');
                }
            }

            self::assertStateConsistency($model);
        });

        static::deleting(function (): void {
            throw new LogicException('Deposit requests cannot be deleted.');
        });
    }

    private static function assertStateConsistency(DepositRequest $model): void
    {
        $fail = fn (string $message) => throw new LedgerInvariantViolationException($message);
        $hasCredit = $model->credit_transaction_id !== null || $model->credited_amount_atomic !== null;

        match ($model->status) {
            DepositStatus::Pending => $hasCredit ? $fail('A pending deposit cannot carry a credit.') : null,
            DepositStatus::Processing => $hasCredit || $model->claimed_by === null || $model->claimed_at === null
                ? $fail('A processing deposit must record who claimed it and carry no credit.') : null,
            DepositStatus::Approved => $model->credit_transaction_id === null || $model->credited_amount_atomic === null
                || $model->received_amount_minor === null || $model->exchange_rate === null || $model->exchange_rate_source === null
                || $model->approved_at === null || $model->processed_by === null || $model->rejection_reason !== null
                ? $fail('An approved deposit must carry its credit, rate and approver.') : null,
            DepositStatus::Rejected => $hasCredit || $model->rejection_reason === null || $model->rejected_at === null || $model->processed_by === null
                ? $fail('A rejected deposit must carry its reason and no credit.') : null,
            DepositStatus::Cancelled => $hasCredit || $model->cancelled_at === null
                ? $fail('A cancelled deposit must carry no credit.') : null,
        };
    }
}
