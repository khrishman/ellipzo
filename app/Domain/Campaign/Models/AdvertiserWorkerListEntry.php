<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Models;

use App\Domain\Campaign\Enums\WorkerListType;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One worker on one of an advertiser's lists (blocked or favourite).
 * Written only by WorkerListService.
 *
 * @property int $id
 * @property int $advertiser_id
 * @property int $worker_id
 * @property WorkerListType $list
 */
#[Fillable([])]
class AdvertiserWorkerListEntry extends Model
{
    protected $table = 'advertiser_worker_lists';

    protected function casts(): array
    {
        return [
            'list' => WorkerListType::class,
        ];
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'worker_id');
    }

    public function advertiser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'advertiser_id');
    }
}
