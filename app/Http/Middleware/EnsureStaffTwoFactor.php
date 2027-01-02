<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * When config('two_factor.required_for_staff') is on, anyone with a
 * staff role is sent to Settings > Security until two-step login is on.
 * Runs on every admin route.
 */
final class EnsureStaffTwoFactor
{
    public static function appliesTo(User $user): bool
    {
        return (bool) config('two_factor.required_for_staff', false) && $user->roles()->exists();
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && self::appliesTo($user) && ! $user->hasTwoFactorEnabled()) {
            return redirect()->route('settings.security.show')->with('status', 'two-factor-required');
        }

        return $next($request);
    }
}
