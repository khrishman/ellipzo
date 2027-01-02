<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\TwoFactor\TwoFactorAuthenticator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The second step of logging in for accounts with two-step login: the
 * password (or Google) was accepted, and the user now enters the code
 * from their authenticator app or one of their recovery codes. Until
 * then nobody is signed in; the session only remembers who is waiting,
 * for config('two_factor.challenge_minutes').
 */
final class TwoFactorChallengeController extends Controller
{
    private const string SESSION_KEY = 'login.two_factor';

    public static function start(Request $request, User $user, bool $remember): RedirectResponse
    {
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, [
            'id' => $user->id,
            'remember' => $remember,
            'expires_at' => Carbon::now()->addMinutes(max(1, (int) config('two_factor.challenge_minutes', 10)))->getTimestamp(),
        ]);

        return redirect()->route('two-factor.challenge');
    }

    public function create(Request $request): Response|RedirectResponse
    {
        if ($this->pendingUser($request) === null) {
            return redirect()->route('login');
        }

        return Inertia::render('auth/two-factor-challenge');
    }

    public function store(Request $request, TwoFactorAuthenticator $twoFactor): RedirectResponse
    {
        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:20'],
            'recovery_code' => ['nullable', 'string', 'max:20'],
        ]);

        $user = $this->pendingUser($request);

        if ($user === null) {
            return redirect()->route('login')->with('status', 'That sign-in took too long. Please log in again.');
        }

        $code = trim((string) ($validated['recovery_code'] ?? '')) !== ''
            ? (string) $validated['recovery_code']
            : (string) ($validated['code'] ?? '');

        if ($code === '' || ! $twoFactor->verify($user, $code)) {
            throw ValidationException::withMessages([
                'code' => 'That code didn\'t work. Check the app and try again, or use a recovery code.',
            ]);
        }

        $remember = (bool) $request->session()->get(self::SESSION_KEY.'.remember', false);
        $request->session()->forget(self::SESSION_KEY);

        Auth::login($user, $remember);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard', absolute: false));
    }

    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get(self::SESSION_KEY);

        if (! is_array($pending) || ! isset($pending['id'], $pending['expires_at']) || (int) $pending['expires_at'] < Carbon::now()->getTimestamp()) {
            $request->session()->forget(self::SESSION_KEY);

            return null;
        }

        $user = User::query()->find((int) $pending['id']);

        return $user !== null && $user->hasTwoFactorEnabled() ? $user : null;
    }
}
