<?php

declare(strict_types=1);

namespace App\Domain\Notification\Models;

use App\Domain\Notification\Enums\NotificationType;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A user's email choice for one notification type. A missing row means
 * the type's default (NotificationType::emailByDefault()).
 *
 * @property int $id
 * @property int $user_id
 * @property NotificationType $type
 * @property bool $email
 */
final class NotificationPreference extends Model
{
    protected $fillable = ['user_id', 'type', 'email'];

    protected function casts(): array
    {
        return [
            'type' => NotificationType::class,
            'email' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
