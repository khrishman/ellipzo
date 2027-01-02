<?php

declare(strict_types=1);

namespace App\Domain\Risk\Detectors;

use App\Domain\Risk\Contracts\IpCountryResolver;
use App\Domain\Risk\Support\IpAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Looks the IP up in ip_country_ranges, filled by
 * php artisan risk:import-ip-countries. An empty table finds nothing.
 */
final class DatabaseIpCountry implements IpCountryResolver
{
    public function countryFor(Request $request, string $ip): ?string
    {
        return self::lookup($ip);
    }

    public static function lookup(string $ip): ?string
    {
        $key = IpAddress::toBinary16($ip);

        if ($key === null) {
            return null;
        }

        $row = DB::table('ip_country_ranges')
            ->where('range_start', '<=', $key)
            ->orderByDesc('range_start')
            ->first(['range_end', 'country_code']);

        if ($row === null || strcmp((string) $row->range_end, $key) < 0) {
            return null;
        }

        return (string) $row->country_code;
    }
}
