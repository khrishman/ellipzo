<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Models;

use App\Domain\Campaign\Enums\CampaignStatus;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Models\Country;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An advertiser's campaign: one task that up to `slots` workers can each
 * complete once. Every column is written by CampaignService or
 * SubmissionService with explicit assignment; nothing is mass-assignable.
 *
 * @property string $id
 * @property int $advertiser_id
 * @property string $title
 * @property string $instructions
 * @property string $proof_instructions
 * @property string|null $task_url
 * @property int $reward_atomic
 * @property int $slots
 * @property int $budget_atomic
 * @property int $slots_claimed
 * @property int $approved_count
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property CampaignStatus $status
 * @property string|null $review_note
 * @property int|null $reviewed_by
 * @property Carbon|null $submitted_at
 * @property Carbon|null $reviewed_at
 * @property Carbon|null $activated_at
 * @property Carbon|null $finished_at
 */
#[Fillable([])]
class Campaign extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'reward_atomic' => 'integer',
            'slots' => 'integer',
            'budget_atomic' => 'integer',
            'slots_claimed' => 'integer',
            'approved_count' => 'integer',
            'status' => CampaignStatus::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'activated_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function advertiser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'advertiser_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function countries(): BelongsToMany
    {
        return $this->belongsToMany(Country::class, 'campaign_countries', 'campaign_id', 'country_code', 'id', 'code');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(CampaignSubmission::class);
    }

    public function reward(): Money
    {
        return Money::fromAtomic($this->reward_atomic, Currency::USD);
    }

    public function budget(): Money
    {
        return Money::fromAtomic($this->budget_atomic, Currency::USD);
    }

    public function slotsLeft(): int
    {
        return max(0, $this->slots - $this->slots_claimed);
    }

    /** Budget that approved submissions have already paid out. */
    public function spent(): Money
    {
        return $this->reward()->multiplyByInteger($this->approved_count);
    }

    public function hasEnded(?Carbon $now = null): bool
    {
        return $this->ends_at !== null && $this->ends_at->lte($now ?? Carbon::now());
    }

    public function hasStarted(?Carbon $now = null): bool
    {
        return $this->starts_at === null || $this->starts_at->lte($now ?? Carbon::now());
    }

    /** Open for new submissions right now (ignores who is asking). */
    public function isOpen(?Carbon $now = null): bool
    {
        return $this->status === CampaignStatus::Active
            && $this->hasStarted($now)
            && ! $this->hasEnded($now)
            && $this->slotsLeft() > 0;
    }
}
