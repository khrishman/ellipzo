<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Enums;

/**
 * Who may do a campaign, on top of its countries and minimum worker level.
 * Workers an advertiser has blocked never can.
 */
enum WorkerAudience: string
{
    case Everyone = 'everyone';
    case Favourites = 'favourites';

    public function label(): string
    {
        return match ($this) {
            self::Everyone => 'Everyone',
            self::Favourites => 'Only my favourite workers',
        };
    }
}
