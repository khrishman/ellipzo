<?php

declare(strict_types=1);

namespace App\Domain\Support\Models;

use App\Domain\Support\Enums\MessageKind;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One message on a ticket. Append-only: a message is never edited or
 * deleted, so the thread stays a true record of what was said.
 */
#[Fillable([])]
class SupportMessage extends Model
{
    use HasUlids;

    public const ?string UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'kind' => MessageKind::class,
        ];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'ticket_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Support messages cannot be changed.');
        });

        static::deleting(function (): void {
            throw new LogicException('Support messages cannot be deleted.');
        });
    }
}
