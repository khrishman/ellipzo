<?php

declare(strict_types=1);

namespace App\Domain\Referral\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Remembers the invite code a visitor arrived with until they sign up,
 * in the session and in a cookie, so it survives the Google sign-in
 * round trip and a visitor who comes back a few days later.
 */
final class PendingReferral
{
    public const string SESSION_KEY = 'referral_code';

    public const string COOKIE = 'ellipzo_ref';

    public function __construct(
        private readonly ReferralPolicy $policy,
    ) {}

    public function remember(Request $request, string $code): void
    {
        $code = ReferralService::normalizeCode($code);

        if ($code === null) {
            return;
        }

        $request->session()->put(self::SESSION_KEY, $code);
        Cookie::queue(self::COOKIE, $code, $this->policy->cookieDays() * 24 * 60);
    }

    public function code(Request $request): ?string
    {
        return ReferralService::normalizeCode($request->session()->get(self::SESSION_KEY))
            ?? ReferralService::normalizeCode($request->cookie(self::COOKIE));
    }

    public function forget(Request $request): void
    {
        $request->session()->forget(self::SESSION_KEY);
        Cookie::queue(Cookie::forget(self::COOKIE));
    }
}
