<?php

declare(strict_types=1);

namespace App\Domain\Admin\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A banner shown to every signed-in user while it's live. Written only by
 * SiteNoticeController, with an audit event for each change.
 *
 * @property int $id
 * @property string $message
 * @property string $tone info or warning
 * @property Carbon $starts_at
 * @property Carbon|null $ends_at
 * @property int $created_by
 */
#[Fillable([])]
class SiteNotice extends Model
{
    public const array TONES = ['info', 'warning'];

    public const string CACHE_KEY = 'site_notice:live';

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<SiteNotice>  $query
     * @return Builder<SiteNotice>
     */
    public function scopeLive(Builder $query, ?Carbon $now = null): Builder
    {
        $now ??= Carbon::now();

        return $query
            ->where('starts_at', '<=', $now)
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now));
    }

    public function isLive(?Carbon $now = null): bool
    {
        $now ??= Carbon::now();

        return $this->starts_at->lte($now) && ($this->ends_at === null || $this->ends_at->gt($now));
    }
}
