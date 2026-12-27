<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Enums;

/**
 * pending: the advertiser says they paid; waiting for staff.
 * processing: a staff member has claimed it and is checking the wallet.
 * approved: the money was found and the advertiser's balance credited.
 * rejected / cancelled: closed without moving any money.
 */
enum DepositStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Approved = 'approved';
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
            self::Processing => 'Being checked',
            self::Approved => 'Added to balance',
            self::Rejected => 'Rejected',
            self::Cancelled => 'Cancelled',
        };
    }
}
