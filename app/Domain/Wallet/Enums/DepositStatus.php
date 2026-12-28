<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Enums;

/**
 * pending: waiting for staff - a manual deposit the advertiser says they
 * paid, or an online one the gateway couldn't settle by itself.
 * processing: a staff member has claimed it and is checking the wallet.
 * awaiting_payment: an online deposit sent to the gateway's payment page;
 * Ellipzo is waiting for the gateway to confirm it.
 * approved: the money was found and the advertiser's balance credited.
 * failed: the gateway says the online payment was cancelled or expired.
 * rejected / cancelled: closed without moving any money.
 */
enum DepositStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case AwaitingPayment = 'awaiting_payment';
    case Approved = 'approved';
    case Failed = 'failed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::Processing || $this === self::AwaitingPayment;
    }

    /**
     * @return list<string>
     */
    public static function openValues(): array
    {
        return [self::Pending->value, self::Processing->value, self::AwaitingPayment->value];
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for review',
            self::Processing => 'Being checked',
            self::AwaitingPayment => 'Waiting for payment',
            self::Approved => 'Added to balance',
            self::Failed => 'Payment not completed',
            self::Rejected => 'Rejected',
            self::Cancelled => 'Cancelled',
        };
    }
}
