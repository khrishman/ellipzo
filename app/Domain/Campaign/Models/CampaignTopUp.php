<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Models;

use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Slots added to a live campaign and the budget reserved for them.
 * Written only by CampaignService::changeLive().
 *
 * @property string $id
 * @property string $campaign_id
 * @property int $advertiser_id
 * @property int $slots_added
 * @property int $cost_per_task_atomic
 * @property int $amount_atomic
 */
#[Fillable([])]
class CampaignTopUp extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'slots_added' => 'integer',
            'cost_per_task_atomic' => 'integer',
            'amount_atomic' => 'integer',
        ];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function amount(): Money
    {
        return Money::fromAtomic($this->amount_atomic, Currency::USD);
    }
}
