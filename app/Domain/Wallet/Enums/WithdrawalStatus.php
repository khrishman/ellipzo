<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Enums;

/**
 * pending: funds are locked in earning_held, waiting for staff.
 * processing: a staff member has claimed the request and is paying it.
 * paid / rejected / cancelled: terminal. Only pending and processing
 * count as "open" - a user can have at most one open request, enforced by
 * a unique index on withdrawal_requests (user_id, open_flag).
 */
enum WithdrawalStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Paid = 'paid';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::Processing;
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for review',
            self::Processing => 'Being paid',
            self::Paid => 'Paid',
            self::Rejected => 'Rejected',
            self::Cancelled => 'Cancelled',
        };
    }
}
