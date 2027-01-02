<?php

declare(strict_types=1);

namespace App\Domain\Offerwall\Enums;

/**
 * held: reward credited to earning_pending, waiting for its hold to end.
 * available: moved to earning_available (can be withdrawn).
 * reversed: the provider reversed it during the hold; taken back.
 * reversed_late: the provider reversed it after the reward was already
 * available; nothing is taken automatically, staff decide.
 * rejected: recorded but not credited (the worker can't earn, the reward
 * was too large, or nothing was left for the worker).
 */
enum OfferwallConversionStatus: string
{
    case Held = 'held';
    case Available = 'available';
    case Reversed = 'reversed';
    case ReversedLate = 'reversed_late';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Held => 'On hold',
            self::Available => 'Available',
            self::Reversed => 'Reversed by the provider',
            self::ReversedLate => 'Reversed after release',
            self::Rejected => 'Not credited',
        };
    }
}
