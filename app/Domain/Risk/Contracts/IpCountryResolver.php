<?php

declare(strict_types=1);

namespace App\Domain\Risk\Contracts;

use Illuminate\Http\Request;

/**
 * The country an IP address is in, as an upper-case ISO 3166-1 alpha-2
 * code. Bind a provider's implementation by putting its class name in
 * RISK_GEOIP_DRIVER.
 */
interface IpCountryResolver
{
    public function countryFor(Request $request, string $ip): ?string;
}
