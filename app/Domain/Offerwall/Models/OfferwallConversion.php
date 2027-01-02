<?php

declare(strict_types=1);

namespace App\Domain\Offerwall\Models;

use App\Domain\Offerwall\Enums\OfferwallConversionStatus;
use App\Domain\Offerwall\Services\OfferwallWriteContext;
use App\Domain\Wallet\Exceptions\LedgerInvariantViolationException;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One offerwall conversion. Written only by OfferwallService.
 */
#[Fillable([])]
class OfferwallConversion extends Model
{
    use HasUlids;

    private const array IMMUTABLE_FIELDS = ['provider', 'transaction_id', 'user_id', 'revenue_atomic', 'reward_atomic', 'fee_atomic', 'created_at'];

    protected function casts(): array
    {
        return [
            'status' => OfferwallConversionStatus::class,
            'revenue_atomic' => 'integer',
            'reward_atomic' => 'integer',
            'fee_atomic' => 'integer',
            'matures_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected static function booted(): void
    {
        static::saving(function (OfferwallConversion $model): void {
            if (! OfferwallWriteContext::isActive()) {
                throw new LedgerInvariantViolationException('Offerwall conversions can only be written through OfferwallService.');
            }

            if ($model->exists) {
                foreach (array_keys($model->getDirty()) as $field) {
                    if (in_array($field, self::IMMUTABLE_FIELDS, true)) {
                        throw new LedgerInvariantViolationException('This field on an offerwall conversion cannot be changed.');
                    }
                }
            }

            if ($model->reward_atomic + $model->fee_atomic > $model->revenue_atomic && $model->status !== OfferwallConversionStatus::Rejected) {
                throw new LedgerInvariantViolationException('An offerwall conversion cannot pay out more than it earned.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('Offerwall conversions cannot be deleted.');
        });
    }
}
