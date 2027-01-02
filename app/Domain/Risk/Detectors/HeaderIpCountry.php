<?php

declare(strict_types=1);

namespace App\Domain\Risk\Detectors;

use App\Domain\Risk\Contracts\IpCountryResolver;
use Illuminate\Http\Request;

/**
 * Reads the country a CDN has already worked out, such as Cloudflare's
 * CF-IPCountry. Only switch this on when the site really is behind that
 * CDN: otherwise anyone can send the header.
 */
final class HeaderIpCountry implements IpCountryResolver
{
    public function __construct(private readonly string $header) {}

    public function countryFor(Request $request, string $ip): ?string
    {
        $value = strtoupper(trim((string) $request->headers->get($this->header, '')));

        // XX = unknown, T1 = Tor (Cloudflare); neither is a country.
        if (preg_match('/^[A-Z]{2}$/', $value) !== 1 || in_array($value, ['XX', 'T1'], true)) {
            return null;
        }

        return $value;
    }
}
