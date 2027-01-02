<?php

declare(strict_types=1);

namespace App\Domain\Risk\Services;

use Illuminate\Http\Request;

/**
 * Reads the device id (a random value in an encrypted, http-only cookie
 * set by EnsureDeviceCookie) and the browser fingerprint (a short hash
 * set by the site's own script), and turns them into keyed hashes. Only
 * the hashes are stored, so a leaked table can't be matched against
 * another site's data.
 */
final class DeviceIdentity
{
    /** Set by EnsureDeviceCookie on the request that first issues the cookie. */
    public const string ATTRIBUTE = 'risk.device_id';

    public static function deviceId(Request $request): ?string
    {
        $value = $request->attributes->get(self::ATTRIBUTE) ?? $request->cookie((string) config('risk.cookies.device'));

        return is_string($value) && self::isDeviceId($value) ? $value : null;
    }

    public static function fingerprint(Request $request): ?string
    {
        $value = $request->cookie((string) config('risk.cookies.fingerprint'));

        return is_string($value) && preg_match('/^[a-f0-9]{16,64}$/', $value) === 1 ? $value : null;
    }

    public static function isDeviceId(string $value): bool
    {
        return preg_match('/^[A-Za-z0-9]{32,64}$/', $value) === 1;
    }

    public static function hash(string $purpose, string $value): string
    {
        return hash_hmac('sha256', $purpose.':'.$value, (string) config('app.key'));
    }
}
