<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services;

use Closure;

/**
 * Marks code running inside WithdrawalService, the only intended writer
 * of WithdrawalRequest rows. Same depth-counter shape as
 * LedgerWriteContext, so a retried transaction always re-enters clean.
 */
final class WithdrawalWriteContext
{
    private static int $depth = 0;

    public static function run(Closure $callback): mixed
    {
        self::$depth++;

        try {
            return $callback();
        } finally {
            self::$depth--;
        }
    }

    public static function isActive(): bool
    {
        return self::$depth > 0;
    }
}
