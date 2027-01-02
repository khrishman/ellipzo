<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Enums;

/**
 * The two lists an advertiser keeps. Blocked workers can't see or do any
 * of the advertiser's tasks; favourites can do tasks limited to
 * favourites (and every other task, like anyone else).
 */
enum WorkerListType: string
{
    case Blocked = 'blocked';
    case Favourite = 'favourite';

    public function label(): string
    {
        return match ($this) {
            self::Blocked => 'Blocked',
            self::Favourite => 'Favourite',
        };
    }
}
