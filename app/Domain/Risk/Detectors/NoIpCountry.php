<?php

declare(strict_types=1);

namespace App\Domain\Risk\Detectors;

use App\Domain\Risk\Contracts\IpCountryResolver;
use Illuminate\Http\Request;

final class NoIpCountry implements IpCountryResolver
{
    public function countryFor(Request $request, string $ip): ?string
    {
        return null;
    }
}
