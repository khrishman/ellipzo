<?php

declare(strict_types=1);

namespace App\Support\TwoFactor;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Optional two-step login with an authenticator app. The secret and the
 * hashed recovery codes are stored encrypted on the user row; recovery
 * codes are shown once, when they are made.
 */
final class TwoFactorAuthenticator
{
    public function isEnabled(User $user): bool
    {
        return $user->hasTwoFactorEnabled();
    }

    /** Starts (or restarts) setup: a new secret that only counts once confirmed. */
    public function begin(User $user): string
    {
        $secret = Totp::generateSecret();

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_step' => null,
        ])->save();

        return $secret;
    }

    /**
     * Finishes setup when the code from the app matches.
     *
     * @return list<string>|null the recovery codes to show once, or null when the code was wrong
     */
    public function confirm(User $user, string $code): ?array
    {
        if ($this->isEnabled($user) || ! is_string($user->two_factor_secret) || $user->two_factor_secret === '') {
            return null;
        }

        $step = Totp::verify($user->two_factor_secret, $code);

        if ($step === null) {
            return null;
        }

        $codes = self::makeRecoveryCodes();

        $user->forceFill([
            'two_factor_confirmed_at' => Carbon::now(),
            'two_factor_last_step' => $step,
            'two_factor_recovery_codes' => array_map(self::hashRecoveryCode(...), $codes),
        ])->save();

        return $codes;
    }

    /**
     * Checks a code from the app, or a recovery code (used up once it
     * works). Locks the user row so two requests can't both use one code.
     */
    public function verify(User $user, string $code): bool
    {
        return DB::transaction(function () use ($user, $code): bool {
            /** @var User|null $locked */
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->first();

            if ($locked === null || ! $this->isEnabled($locked)) {
                return false;
            }

            $step = Totp::verify((string) $locked->two_factor_secret, $code, $locked->two_factor_last_step);

            if ($step !== null) {
                $locked->forceFill(['two_factor_last_step' => $step])->save();
                $user->setRawAttributes($locked->getAttributes(), true);

                return true;
            }

            $normalised = self::normaliseRecoveryCode($code);

            if ($normalised === null) {
                return false;
            }

            $hash = self::hashRecoveryCode($normalised);
            $remaining = [];
            $matched = false;

            foreach ((array) $locked->two_factor_recovery_codes as $stored) {
                if (! $matched && is_string($stored) && hash_equals($stored, $hash)) {
                    $matched = true;

                    continue;
                }

                $remaining[] = $stored;
            }

            if ($matched) {
                $locked->forceFill(['two_factor_recovery_codes' => $remaining])->save();
                $user->setRawAttributes($locked->getAttributes(), true);
            }

            return $matched;
        });
    }

    /** @return list<string>|null new codes, or null when the check code was wrong */
    public function regenerateRecoveryCodes(User $user, string $code): ?array
    {
        if (! $this->verify($user, $code)) {
            return null;
        }

        $codes = self::makeRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => array_map(self::hashRecoveryCode(...), $codes)])->save();

        return $codes;
    }

    public function disable(User $user, string $code): bool
    {
        if (! $this->verify($user, $code)) {
            return false;
        }

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_step' => null,
        ])->save();

        return true;
    }

    public function remainingRecoveryCodes(User $user): int
    {
        return count((array) $user->two_factor_recovery_codes);
    }

    /** "ABCD EFGH ..." for typing into an app by hand. */
    public static function formatSecret(string $secret): string
    {
        return trim(chunk_split($secret, 4, ' '));
    }

    /** @return list<string> */
    private static function makeRecoveryCodes(): array
    {
        $count = max(4, (int) config('two_factor.recovery_codes', 8));
        $codes = [];

        while (count($codes) < $count) {
            $codes[] = strtolower(Str::random(5)).'-'.strtolower(Str::random(5));
            $codes = array_values(array_unique($codes));
        }

        return $codes;
    }

    private static function normaliseRecoveryCode(string $code): ?string
    {
        $code = strtolower(preg_replace('/\s+/', '', $code) ?? '');

        return preg_match('/^[a-z0-9]{5}-[a-z0-9]{5}$/', $code) === 1 ? $code : null;
    }

    private static function hashRecoveryCode(string $code): string
    {
        return hash_hmac('sha256', 'recovery:'.$code, (string) config('app.key'));
    }
}
