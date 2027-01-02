<?php

declare(strict_types=1);

namespace App\Domain\Risk\Models;

use App\Domain\Risk\Enums\RiskEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One recorded moment (sign-up, login, task, withdrawal) with the IP
 * address, browser and hashed device ids it came from. Written only by
 * RiskSignalRecorder; deleted after config('risk.retention_days') by
 * risk:prune-signals.
 *
 * @property int $id
 * @property int $user_id
 * @property RiskEvent $event
 * @property string|null $ip_address
 * @property string|null $ip_country
 * @property string|null $device_hash
 * @property string|null $fingerprint_hash
 * @property string|null $user_agent
 * @property string|null $proxy_reason
 * @property Carbon $created_at
 */
final class RiskSignal extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'event' => RiskEvent::class,
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
