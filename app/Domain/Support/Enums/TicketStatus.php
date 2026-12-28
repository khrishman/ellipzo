<?php

declare(strict_types=1);

namespace App\Domain\Support\Enums;

/**
 * open: waiting for staff (new, or the user replied).
 * answered: staff replied and the ticket waits for the user.
 * closed: the user marked it solved, or staff closed it.
 */
enum TicketStatus: string
{
    case Open = 'open';
    case Answered = 'answered';
    case Closed = 'closed';

    public function isActive(): bool
    {
        return $this !== self::Closed;
    }

    /** What the user sees. */
    public function label(): string
    {
        return match ($this) {
            self::Open => 'Waiting for our team',
            self::Answered => 'Replied, waiting for you',
            self::Closed => 'Closed',
        };
    }

    /** What staff see. */
    public function staffLabel(): string
    {
        return match ($this) {
            self::Open => 'Needs a reply',
            self::Answered => 'Waiting for the user',
            self::Closed => 'Closed',
        };
    }
}
