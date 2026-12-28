<?php

declare(strict_types=1);

namespace App\Domain\Support\Enums;

enum MessageKind: string
{
    /** Written by the ticket's owner. */
    case User = 'user';

    /** A staff reply the user can read. */
    case Staff = 'staff';

    /** An internal staff note. Never shown to the user. */
    case Note = 'note';
}
