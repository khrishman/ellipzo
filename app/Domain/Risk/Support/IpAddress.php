<?php

declare(strict_types=1);

namespace App\Domain\Risk\Support;

/**
 * Small, dependency-free helpers for IPv4/IPv6 addresses: 16-byte keys
 * that sort in address order (IPv4 as ::ffff:a.b.c.d) and CIDR checks.
 */
final class IpAddress
{
    /** 16 raw bytes, or null when the string is not an IP address. */
    public static function toBinary16(string $ip): ?string
    {
        $packed = @inet_pton(trim($ip));

        if ($packed === false) {
            return null;
        }

        if (strlen($packed) === 4) {
            return str_repeat("\0", 10)."\xff\xff".$packed;
        }

        return strlen($packed) === 16 ? $packed : null;
    }

    public static function isValid(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false;
    }

    /** "103.10.28.0/22" or a single address; false for anything malformed. */
    public static function inCidr(string $ip, string $cidr): bool
    {
        $cidr = trim($cidr);
        [$network, $bits] = str_contains($cidr, '/') ? explode('/', $cidr, 2) : [$cidr, null];

        $ipPacked = @inet_pton($ip);
        $networkPacked = @inet_pton($network);

        if ($ipPacked === false || $networkPacked === false || strlen($ipPacked) !== strlen($networkPacked)) {
            return false;
        }

        $maxBits = strlen($ipPacked) * 8;
        $bits = $bits === null ? $maxBits : (ctype_digit($bits) ? (int) $bits : -1);

        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);

        if (substr($ipPacked, 0, $fullBytes) !== substr($networkPacked, 0, $fullBytes)) {
            return false;
        }

        $remaining = $bits % 8;

        if ($remaining === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remaining)) & 0xFF;

        return (ord($ipPacked[$fullBytes]) & $mask) === (ord($networkPacked[$fullBytes]) & $mask);
    }
}
