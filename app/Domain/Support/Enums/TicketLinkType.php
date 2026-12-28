<?php

declare(strict_types=1);

namespace App\Domain\Support\Enums;

/**
 * The user's own item a ticket can point at. Stored in
 * support_tickets.linked_type, so never rename a value.
 */
enum TicketLinkType: string
{
    case Submission = 'submission';
    case Withdrawal = 'withdrawal';
    case Deposit = 'deposit';
    case Campaign = 'campaign';
}
