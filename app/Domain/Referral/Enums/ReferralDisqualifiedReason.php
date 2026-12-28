<?php

declare(strict_types=1);

namespace App\Domain\Referral\Enums;

/**
 * Why a referral stopped paying commission for good.
 */
enum ReferralDisqualifiedReason: string
{
    /** The referrer and the friend withdraw to the same payout number. */
    case SharedPayoutAccount = 'shared_payout_account';

    public function label(): string
    {
        return match ($this) {
            self::SharedPayoutAccount => 'Shares a payout account with you',
        };
    }
}
