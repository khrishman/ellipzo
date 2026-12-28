<?php

declare(strict_types=1);

namespace App\Domain\Referral\Models;

use App\Domain\Referral\Enums\ReferralDisqualifiedReason;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Who invited whom. Written by ReferralService (at sign-up) and
 * ReferralCommissions (running total, disqualification) only.
 *
 * @property string $id
 * @property int $referrer_id
 * @property int $referred_id
 * @property int $commission_bps
 * @property Carbon|null $commission_ends_at
 * @property int $commission_earned_atomic
 * @property Carbon|null $disqualified_at
 * @property ReferralDisqualifiedReason|null $disqualified_reason
 * @property Carbon $created_at
 */
#[Fillable([])]
class Referral extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'commission_bps' => 'integer',
            'commission_ends_at' => 'datetime',
            'commission_earned_atomic' => 'integer',
            'disqualified_at' => 'datetime',
            'disqualified_reason' => ReferralDisqualifiedReason::class,
        ];
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_id');
    }

    public function referred(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_id');
    }

    public function commissionEarned(): Money
    {
        return Money::fromAtomic($this->commission_earned_atomic, Currency::USD);
    }

    public function isDisqualified(): bool
    {
        return $this->disqualified_at !== null;
    }

    /** True while a task approved at $at would still earn commission. */
    public function paysCommissionAt(Carbon $at): bool
    {
        if ($this->isDisqualified() || $this->commission_bps <= 0) {
            return false;
        }

        return $this->commission_ends_at === null || $at->lt($this->commission_ends_at);
    }
}
