<?php

declare(strict_types=1);

namespace App\Domain\Support\Enums;

/**
 * What a ticket is about, picked by the user. Stored in
 * support_tickets.category, so never rename a value.
 */
enum TicketCategory: string
{
    case Task = 'task';
    case Withdrawal = 'withdrawal';
    case Deposit = 'deposit';
    case Campaign = 'campaign';
    case Account = 'account';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Task => 'A task or submission',
            self::Withdrawal => 'A withdrawal',
            self::Deposit => 'A deposit',
            self::Campaign => 'A campaign',
            self::Account => 'My account',
            self::Other => 'Something else',
        };
    }

    /** The kind of item a ticket in this category can be linked to. */
    public function linkType(): ?TicketLinkType
    {
        return match ($this) {
            self::Task => TicketLinkType::Submission,
            self::Withdrawal => TicketLinkType::Withdrawal,
            self::Deposit => TicketLinkType::Deposit,
            self::Campaign => TicketLinkType::Campaign,
            self::Account, self::Other => null,
        };
    }
}
