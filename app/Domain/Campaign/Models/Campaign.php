<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Models;

use App\Domain\Campaign\Data\PlatformFeeTerms;
use App\Domain\Campaign\Enums\CampaignStatus;
use App\Domain\Campaign\Enums\PlatformFeeMode;
use App\Domain\Campaign\Enums\WorkerAudience;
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
 * @property int $review_days
 * @property int $proof_images_required
 * @property int $reward_atomic
 * @property int $platform_fee_bps
 * @property PlatformFeeMode $platform_fee_mode
 * @property int $platform_fee_atomic
 * @property int $slots
 * @property int $budget_atomic
 * @property int $slots_claimed
 * @property int $approved_count
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property WorkerAudience $worker_audience
 * @property int $min_worker_level
 * @property int|null $daily_limit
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
            'review_days' => 'integer',
            'proof_images_required' => 'integer',
            'platform_fee_bps' => 'integer',
            'platform_fee_mode' => PlatformFeeMode::class,
            'platform_fee_atomic' => 'integer',
            'slots' => 'integer',
            'budget_atomic' => 'integer',
            'slots_claimed' => 'integer',
            'approved_count' => 'integer',
            'status' => CampaignStatus::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'worker_audience' => WorkerAudience::class,
            'min_worker_level' => 'integer',
            'daily_limit' => 'integer',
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

    public function topUps(): HasMany
    {
        return $this->hasMany(CampaignTopUp::class);
    }

    public function reward(): Money
    {
        return Money::fromAtomic($this->reward_atomic, Currency::USD);
    }

    /** Ellipzo's fee on each approved task. */
    public function platformFee(): Money
    {
        return Money::fromAtomic($this->platform_fee_atomic, Currency::USD);
    }

    public function platformFeeTerms(): PlatformFeeTerms
    {
        return new PlatformFeeTerms($this->platform_fee_bps, $this->platform_fee_mode ?? PlatformFeeMode::OnTop);
    }

    /** What a worker is credited for one approved task. */
    public function workerReward(): Money
    {
        return $this->platform_fee_mode === PlatformFeeMode::FromReward
            ? $this->reward()->subtract($this->platformFee())
            : $this->reward();
    }

    /** What the advertiser pays for one approved task (worker reward + fee). */
    public function costPerTask(): Money
    {
        return $this->workerReward()->add($this->platformFee());
    }

    /** What approval reserves: slots x cost per task. */
    public function budget(): Money
    {
        return Money::fromAtomic($this->budget_atomic, Currency::USD);
    }

    /**
     * Sets the fee snapshot and the budget from $terms. Only for
     * campaigns that have not been funded yet (CampaignService decides).
     */
    public function applyPlatformFee(PlatformFeeTerms $terms): void
    {
        $this->platform_fee_bps = $terms->basisPoints;
        $this->platform_fee_mode = $terms->mode;
        $this->platform_fee_atomic = $terms->feeFor($this->reward())->atomic();
        $this->budget_atomic = $terms->costPerTaskFor($this->reward())->multiplyByInteger($this->slots)->atomic();
    }

    public function isLive(): bool
    {
        return in_array($this->status, [CampaignStatus::Active, CampaignStatus::Paused], true);
    }

    /** Submissions received since the start of today (app time zone). */
    public function submissionsToday(?Carbon $now = null): int
    {
        return $this->submissions()->where('created_at', '>=', ($now ?? Carbon::now())->copy()->startOfDay())->count();
    }

    public function slotsLeft(): int
    {
        return max(0, $this->slots - $this->slots_claimed);
    }

    /** Budget that approved submissions have already used (rewards + fees). */
    public function spent(): Money
    {
        return $this->costPerTask()->multiplyByInteger($this->approved_count);
    }

    /** Platform fees Ellipzo has earned on this campaign so far. */
    public function feesEarned(): Money
    {
        return $this->platformFee()->multiplyByInteger($this->approved_count);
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
