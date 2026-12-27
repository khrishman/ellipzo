<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services;

use LogicException;

/**
 * A keyed hash of a payout account. A plain SHA-256 of a ten-digit
 * mobile number could be reversed by trying every number, so the hash is
 * an HMAC keyed by the app key. Rotating APP_KEY means earlier hashes no
 * longer match new ones.
 */
final class PayoutAccountFingerprint
{
    public function for(string $method, string $destination): string
    {
        $key = (string) config('app.key');

        if ($key === '') {
            throw new LogicException('An application key is required to fingerprint payout accounts.');
        }

        return hash_hmac('sha256', strtolower($method).'|'.trim($destination), $key);
    }
}
