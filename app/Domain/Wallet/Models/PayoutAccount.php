<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Models;

use App\Domain\Wallet\Exceptions\LedgerInvariantViolationException;
use App\Domain\Wallet\Services\WithdrawalWriteContext;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A payout account a user has withdrawn to, kept only as a keyed hash
 * (see PayoutAccountFingerprint). Written by WithdrawalService alone.
 */
#[Fillable([])]
class PayoutAccount extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected static function booted(): void
    {
        $guard = function (): void {
            if (! WithdrawalWriteContext::isActive()) {
                throw new LedgerInvariantViolationException('Payout accounts can only be written through WithdrawalService.');
            }
        };

        static::creating($guard);
        static::updating($guard);

        static::deleting(function (): void {
            throw new LogicException('Payout accounts cannot be deleted.');
        });
    }
}
