<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Models;

use App\Domain\Campaign\Enums\SubmissionStatus;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A worker's proof for one campaign. Written only by SubmissionService.
 *
 * @property string $id
 * @property string $campaign_id
 * @property int $worker_id
 * @property SubmissionStatus $status
 * @property string $proof_text
 * @property string|null $proof_url
 * @property int $reward_atomic
 * @property int $worker_amount_atomic
 * @property int $platform_fee_atomic
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property string|null $rejection_reason
 * @property Carbon|null $available_at
 * @property Carbon|null $matured_at
 */
#[Fillable([])]
class CampaignSubmission extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'status' => SubmissionStatus::class,
            'reward_atomic' => 'integer',
            'worker_amount_atomic' => 'integer',
            'platform_fee_atomic' => 'integer',
            'reviewed_at' => 'datetime',
            'available_at' => 'datetime',
            'matured_at' => 'datetime',
        ];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'worker_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** The reward the campaign advertised when the worker submitted. */
    public function reward(): Money
    {
        return Money::fromAtomic($this->reward_atomic, Currency::USD);
    }

    /** What the worker is credited when this submission is approved. */
    public function workerAmount(): Money
    {
        return Money::fromAtomic($this->worker_amount_atomic, Currency::USD);
    }

    /** Ellipzo's fee on this submission once approved. */
    public function platformFee(): Money
    {
        return Money::fromAtomic($this->platform_fee_atomic, Currency::USD);
    }

    /** What approving this submission takes from the campaign budget. */
    public function cost(): Money
    {
        return $this->workerAmount()->add($this->platformFee());
    }
}
