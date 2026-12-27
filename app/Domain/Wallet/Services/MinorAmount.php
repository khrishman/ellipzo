<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services;

/**
 * Two-decimal amounts in a provider currency (NPR at launch), kept as
 * integer minor units (paisa). Used for what an advertiser sent and what
 * arrived in a merchant wallet - never for ledger amounts, which are USD
 * Money.
 */
final class MinorAmount
{
    /**
     * "5000", "5000.5" or "5000.50" -> 500050. Null for anything else,
     * zero, or more than 999,999,999,999.99.
     */
    public static function parse(string $amount): ?int
    {
        $amount = str_replace(',', '', trim($amount));

        if (preg_match('/^(0|[1-9]\d{0,11})(?:\.(\d{1,2}))?$/', $amount, $matches) !== 1) {
            return null;
        }

        $minor = ((int) $matches[1]) * 100 + (int) str_pad($matches[2] ?? '', 2, '0');

        return $minor > 0 ? $minor : null;
    }

    public static function format(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }
}
