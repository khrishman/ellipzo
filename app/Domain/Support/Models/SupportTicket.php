<?php

declare(strict_types=1);

namespace App\Domain\Support\Models;

use App\Domain\Support\Enums\TicketCategory;
use App\Domain\Support\Enums\TicketLinkType;
use App\Domain\Support\Enums\TicketStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A user's support request. SupportService is the only intended writer.
 * Who opened it, what it is about and what it links to never change, and
 * tickets are never deleted.
 */
#[Fillable([])]
class SupportTicket extends Model
{
    use HasUlids;

    private const array IMMUTABLE_FIELDS = ['user_id', 'category', 'subject', 'linked_type', 'linked_id', 'created_at'];

    protected function casts(): array
    {
        return [
            'status' => TicketStatus::class,
            'category' => TicketCategory::class,
            'linked_type' => TicketLinkType::class,
            'assigned_at' => 'datetime',
            'last_user_message_at' => 'datetime',
            'last_staff_message_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** Short reference shown to users and staff, from the ULID's random tail. */
    public function reference(): string
    {
        return strtoupper(substr((string) $this->id, -8));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class, 'ticket_id');
    }

    protected static function booted(): void
    {
        static::updating(function (SupportTicket $model): void {
            foreach (self::IMMUTABLE_FIELDS as $field) {
                if ($model->isDirty($field)) {
                    throw new LogicException('This field on a support ticket cannot be changed.');
                }
            }
        });

        static::deleting(function (): void {
            throw new LogicException('Support tickets cannot be deleted.');
        });
    }
}
