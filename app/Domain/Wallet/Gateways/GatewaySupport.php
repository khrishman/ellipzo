<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Gateways;

/**
 * Small helpers shared by the gateway classes.
 */
final class GatewaySupport
{
    /**
     * Keeps a gateway's status word safe to store and show to staff.
     */
    public static function status(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $clean = substr((string) preg_replace('/[^A-Za-z0-9 _-]/', '', $value), 0, 40);

        return $clean === '' ? null : $clean;
    }

    /**
     * A gateway transaction code we are willing to store and match on.
     */
    public static function reference(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $value = trim((string) $value);

        // Underscores too: Stripe's ids look like pi_3Nx... and re_3Nx...
        return preg_match('/^[A-Za-z0-9_-]{3,100}$/', $value) === 1 ? $value : null;
    }

    /**
     * Whether the app runs in an environment where a test gateway must
     * never take payments, because test payments are not real money.
     */
    public static function testModeForbidden(): bool
    {
        return app()->isProduction();
    }
}
