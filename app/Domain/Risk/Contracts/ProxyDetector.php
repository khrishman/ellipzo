<?php

declare(strict_types=1);

namespace App\Domain\Risk\Contracts;

use Illuminate\Http\Request;

/**
 * Says whether a request looks like it came through a VPN, proxy or data
 * centre. Bind a provider's implementation by putting its class name in
 * RISK_PROXY_DRIVER.
 */
interface ProxyDetector
{
    /** A short staff-facing reason, or null when nothing looks wrong. */
    public function check(Request $request, string $ip): ?string;
}
