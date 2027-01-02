<?php

declare(strict_types=1);

namespace App\Domain\Risk\Detectors;

use App\Domain\Risk\Contracts\ProxyDetector;
use Illuminate\Http\Request;

final class NoProxyCheck implements ProxyDetector
{
    public function check(Request $request, string $ip): ?string
    {
        return null;
    }
}
