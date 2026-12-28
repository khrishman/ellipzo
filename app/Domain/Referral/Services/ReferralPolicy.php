<?php

declare(strict_types=1);

namespace App\Domain\Referral\Services;

use InvalidArgumentException;

/**
 * Reads the referral settings from config/referrals.php. A bad
 * commission percent fails loudly instead of paying the wrong amount.
 */
final class ReferralPolicy
{
    public function enabled(): bool
    {
        return (bool) config('referrals.enabled', true);
    }

    /** The commission rate for new sign-ups, in basis points (500 = 5%). */
    public function commissionBasisPoints(): int
    {
        $percent = trim((string) config('referrals.commission_percent', '0'));

        if (preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', $percent, $matches) !== 1) {
            throw new InvalidArgumentException('referrals.commission_percent must be a number like 5 or 2.5.');
        }

        $basisPoints = ((int) $matches[1]) * 100 + (int) str_pad($matches[2] ?? '', 2, '0');

        if ($basisPoints > 10_000) {
            throw new InvalidArgumentException('referrals.commission_percent cannot be more than 100.');
        }

        return $basisPoints;
    }

    /** Days a new referral earns commission for; 0 means no end date. */
    public function commissionDays(): int
    {
        return max(0, (int) config('referrals.commission_days', 365));
    }

    public function cookieDays(): int
    {
        return max(1, (int) config('referrals.cookie_days', 30));
    }

    public function dailySignupLimit(): int
    {
        return max(0, (int) config('referrals.daily_signup_limit', 25));
    }

    /** 500 basis points -> "5", 250 -> "2.5". */
    public static function percentLabel(int $basisPoints): string
    {
        $whole = intdiv($basisPoints, 100);
        $fraction = rtrim(str_pad((string) ($basisPoints % 100), 2, '0', STR_PAD_LEFT), '0');

        return $fraction === '' ? (string) $whole : $whole.'.'.$fraction;
    }
}
