<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Risk\Services\DeviceIdentity;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives each browser a random device id in an encrypted, http-only
 * cookie. It identifies the browser, not the person, and is only used to
 * spot several Ellipzo accounts being run from one browser.
 */
final class EnsureDeviceCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('risk.enabled', true)) {
            $name = (string) config('risk.cookies.device');
            $current = $request->cookie($name);

            if (! is_string($current) || ! DeviceIdentity::isDeviceId($current)) {
                $id = Str::random(40);
                $request->attributes->set(DeviceIdentity::ATTRIBUTE, $id);

                Cookie::queue(Cookie::make(
                    $name,
                    $id,
                    max(1, (int) config('risk.cookies.device_lifetime_days', 730)) * 24 * 60,
                    httpOnly: true,
                    sameSite: 'lax',
                ));
            }
        }

        return $next($request);
    }
}
