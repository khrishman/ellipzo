<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Crypto;

/**
 * Bitcoin-alphabet Base58 decoding (used by TRON and Solana addresses
 * and Solana transaction signatures). Works on byte arrays, so it needs
 * neither bcmath nor gmp.
 */
final class Base58
{
    private const string ALPHABET = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    /**
     * The raw bytes, or null when the text has a character outside the
     * alphabet (0, O, I and l are not in it).
     */
    public static function decode(string $encoded): ?string
    {
        if ($encoded === '' || strlen($encoded) > 128) {
            return null;
        }

        $bytes = [];

        foreach (str_split($encoded) as $character) {
            $carry = strpos(self::ALPHABET, $character);

            if ($carry === false) {
                return null;
            }

            for ($i = 0, $n = count($bytes); $i < $n; $i++) {
                $carry += $bytes[$i] * 58;
                $bytes[$i] = $carry & 0xFF;
                $carry >>= 8;
            }

            while ($carry > 0) {
                $bytes[] = $carry & 0xFF;
                $carry >>= 8;
            }
        }

        // Each leading "1" is a leading zero byte.
        $leadingZeros = strspn($encoded, '1');

        return str_repeat("\0", $leadingZeros).implode('', array_map('chr', array_reverse($bytes)));
    }
}
