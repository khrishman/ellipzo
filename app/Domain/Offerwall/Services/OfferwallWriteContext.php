<?php

declare(strict_types=1);

namespace App\Domain\Offerwall\Services;

use Closure;

/**
 * Marks code running inside OfferwallService, the only writer of
 * OfferwallConversion rows.
 */
final class OfferwallWriteContext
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
