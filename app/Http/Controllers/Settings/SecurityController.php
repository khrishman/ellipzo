<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureStaffTwoFactor;
use App\Support\TwoFactor\Totp;
use App\Support\TwoFactor\TwoFactorAuthenticator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings > Security: turn two-step login on or off, and make new
 * recovery codes. Turning it off or making new codes needs a current
 * code, so someone who only has the open session can't do either.
 */
final class SecurityController extends Controller
{
    private const string CODES_FLASH = 'two_factor_recovery_codes';

    public function __construct(private readonly TwoFactorAuthenticator $twoFactor) {}

    public function show(Request $request): Response
    {
        $user = $request->user();
        $enabled = $this->twoFactor->isEnabled($user);
        $pendingSecret = ! $enabled && is_string($user->two_factor_secret) && $user->two_factor_secret !== '' ? $user->two_factor_secret : null;
        $codes = $request->session()->get(self::CODES_FLASH);

        return Inertia::render('settings/security', [
            'twoFactor' => [
                'enabled' => $enabled,
                'confirmedAt' => $user->two_factor_confirmed_at?->toIso8601String(),
                'recoveryCodesLeft' => $enabled ? $this->twoFactor->remainingRecoveryCodes($user) : 0,
                'setup' => $pendingSecret !== null ? [
                    'secret' => TwoFactorAuthenticator::formatSecret($pendingSecret),
                    'otpauthUrl' => Totp::otpauthUrl((string) config('two_factor.issuer', 'Ellipzo'), $user->email, $pendingSecret),
                ] : null,
            ],
            'recoveryCodes' => is_array($codes) ? array_values($codes) : null,
            'requiredForStaff' => EnsureStaffTwoFactor::appliesTo($user),
            'status' => $request->session()->get('status'),
        ]);
    }

    public function start(Request $request): RedirectResponse
    {
        if ($this->twoFactor->isEnabled($request->user())) {
            return back()->with('status', 'two-factor-already-on');
        }

        $this->twoFactor->begin($request->user());

        return back();
    }

    public function confirm(Request $request): RedirectResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'max:20']]);

        $codes = $this->twoFactor->confirm($request->user(), $validated['code']);

        if ($codes === null) {
            return back()->withErrors(['code' => 'That code didn\'t match. Check the time on your phone and try the newest code.']);
        }

        return back()->with('status', 'two-factor-enabled')->with(self::CODES_FLASH, $codes);
    }

    public function regenerate(Request $request): RedirectResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'max:20']]);

        $codes = $this->twoFactor->regenerateRecoveryCodes($request->user(), $validated['code']);

        if ($codes === null) {
            return back()->withErrors(['regenerate_code' => 'That code didn\'t work.']);
        }

        return back()->with('status', 'recovery-codes-regenerated')->with(self::CODES_FLASH, $codes);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'max:20']]);

        if (! $this->twoFactor->disable($request->user(), $validated['code'])) {
            return back()->withErrors(['disable_code' => 'That code didn\'t work.']);
        }

        return back()->with('status', 'two-factor-disabled');
    }
}
