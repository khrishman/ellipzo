<?php

declare(strict_types=1);

namespace App\Domain\Offerwall\Services;

/**
 * A USD amount from a postback ("0.35", "1", "0.1234567") as ledger atomic
 * units (6 decimals), rounded down. Null for anything that isn't a plain
 * non-negative decimal under one million.
 */
final class OfferwallAmount
{
    public static function atomic(string $value): ?int
    {
        if (preg_match('/^(0|[1-9]\d{0,5})(?:\.(\d{1,12}))?$/', trim($value), $m) !== 1) {
            return null;
        }

        return ((int) $m[1]) * 1_000_000 + (int) substr(str_pad($m[2] ?? '', 6, '0'), 0, 6);
    }
}
