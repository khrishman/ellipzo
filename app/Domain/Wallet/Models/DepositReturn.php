<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Models;

use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Enums\DepositReturnKind;
use App\Domain\Wallet\Enums\DepositReturnStatus;
use App\Domain\Wallet\Exceptions\LedgerInvariantViolationException;
use App\Domain\Wallet\Services\DepositWriteContext;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A refund or chargeback on a credited card deposit. Written only by
 * DepositReturnService (inside DepositWriteContext), never deleted.
 */
#[Fillable([])]
class DepositReturn extends Model
{
    use HasUlids;

    private const array IMMUTABLE_FIELDS = [
        'deposit_request_id',
        'user_id',
        'deposit_method',
        'kind',
        'provider_reference',
        'amount_atomic',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => DepositReturnKind::class,
            'status' => DepositReturnStatus::class,
            'amount_atomic' => 'integer',
            'collected_atomic' => 'integer',
            'collect_count' => 'integer',
            'restored_at' => 'datetime',
        ];
    }

    public function amount(): Money
    {
        return Money::fromAtomic($this->amount_atomic, Currency::USD);
    }

    public function collected(): Money
    {
        return Money::fromAtomic($this->collected_atomic, Currency::USD);
    }

    public function owedAtomic(): int
    {
        return $this->status === DepositReturnStatus::Restored ? 0 : max(0, $this->amount_atomic - $this->collected_atomic);
    }

    public function deposit(): BelongsTo
    {
        return $this->belongsTo(DepositRequest::class, 'deposit_request_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected static function booted(): void
    {
        static::saving(function (DepositReturn $model): void {
            if (! DepositWriteContext::isActive()) {
                throw new LedgerInvariantViolationException('Deposit returns can only be written through DepositReturnService.');
            }

            if ($model->exists) {
                foreach (array_keys($model->getDirty()) as $field) {
                    if (in_array($field, self::IMMUTABLE_FIELDS, true)) {
                        throw new LedgerInvariantViolationException('This field on a deposit return cannot be changed.');
                    }
                }

                if ($model->isDirty('collected_atomic') && $model->collected_atomic < (int) $model->getOriginal('collected_atomic')) {
                    throw new LedgerInvariantViolationException('Collected money on a deposit return only goes up.');
                }

                if ($model->getOriginal('status') === DepositReturnStatus::Restored && $model->status !== DepositReturnStatus::Restored) {
                    throw new LedgerInvariantViolationException('A restored deposit return is final.');
                }
            }

            if ($model->collected_atomic > $model->amount_atomic) {
                throw new LedgerInvariantViolationException('A deposit return cannot collect more than its amount.');
            }

            $expected = match (true) {
                $model->status === DepositReturnStatus::Restored => DepositReturnStatus::Restored,
                $model->collected_atomic === $model->amount_atomic => DepositReturnStatus::Collected,
                default => DepositReturnStatus::Outstanding,
            };

            if ($model->status !== $expected) {
                throw new LedgerInvariantViolationException('A deposit return\'s status must match what was collected.');
            }

            if (($model->status === DepositReturnStatus::Restored) !== ($model->restored_at !== null)) {
                throw new LedgerInvariantViolationException('Only a restored deposit return records when it was restored.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('Deposit returns cannot be deleted.');
        });
    }
}
