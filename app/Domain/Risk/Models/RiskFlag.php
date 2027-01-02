<?php

declare(strict_types=1);

namespace App\Domain\Risk\Models;

use App\Domain\Risk\Enums\RiskFlagKind;
use App\Domain\Risk\Enums\RiskFlagStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something about an account that staff should look at. Written only by
 * RiskFlagService. open_key is "user:kind" while the flag is open and
 * null once reviewed, so an account has at most one open flag per kind
 * (enforced by a unique index).
 *
 * details holds:
 *   linked_user_ids  - other accounts involved (shared device, IP, payout)
 *   match_keys       - what the flag is about, so a cleared flag is not
 *                      raised again for the very same thing
 *   ip_address, ip_country, stated_country, proxy_reason - when relevant
 *
 * @property int $id
 * @property int $user_id
 * @property RiskFlagKind $kind
 * @property RiskFlagStatus $status
 * @property string $summary
 * @property array<string, mixed> $details
 * @property bool $holds_withdrawals
 * @property string|null $open_key
 * @property Carbon $detected_at
 * @property Carbon $last_seen_at
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property string|null $review_note
 */
final class RiskFlag extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'kind' => RiskFlagKind::class,
            'status' => RiskFlagStatus::class,
            'details' => 'array',
            'holds_withdrawals' => 'boolean',
            'detected_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** @return list<int> */
    public function linkedUserIds(): array
    {
        return array_values(array_map('intval', (array) ($this->details['linked_user_ids'] ?? [])));
    }

    /** @return list<string> */
    public function matchKeys(): array
    {
        return array_values(array_map('strval', (array) ($this->details['match_keys'] ?? [])));
    }

    public static function openKey(int $userId, RiskFlagKind $kind): string
    {
        return $userId.':'.$kind->value;
    }
}
