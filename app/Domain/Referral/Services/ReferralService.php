<?php

declare(strict_types=1);

namespace App\Domain\Referral\Services;

use App\Domain\Referral\Models\Referral;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

/**
 * Referral codes and sign-up attribution. The only code that creates
 * referral rows.
 *
 * Fraud guards at sign-up: a code only counts if it belongs to an
 * existing account that isn't suspended or closed, a user can't refer
 * themselves, a user can only ever be referred once (also a unique key),
 * and one code picks up at most daily_signup_limit referrals a day.
 * The sign-up itself always goes ahead; a code that fails a check is
 * just ignored.
 */
final class ReferralService
{
    /** No 0/O, 1/I/L, so a code read out loud or typed by hand still works. */
    private const string ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private const int CODE_LENGTH = 8;

    public function __construct(
        private readonly ReferralPolicy $policy,
    ) {}

    /**
     * The user's referral code, made on first use and never changed
     * afterwards, so links already shared keep working.
     */
    public function codeFor(User $user): string
    {
        if (is_string($user->referral_code) && $user->referral_code !== '') {
            return $user->referral_code;
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                // Only fills an empty code, so two requests racing here
                // can't give one user two different codes.
                User::query()
                    ->whereKey($user->getKey())
                    ->whereNull('referral_code')
                    ->update(['referral_code' => $this->randomCode()]);
            } catch (UniqueConstraintViolationException) {
                continue;
            }

            $code = User::query()->whereKey($user->getKey())->value('referral_code');

            if (is_string($code) && $code !== '') {
                $user->setAttribute('referral_code', $code);
                $user->syncOriginalAttribute('referral_code');

                return $code;
            }
        }

        throw new RuntimeException('Could not make a referral code.');
    }

    public static function normalizeCode(mixed $code): ?string
    {
        if (! is_string($code)) {
            return null;
        }

        $code = strtoupper(trim($code));

        return preg_match('/^['.self::ALPHABET.']{'.self::CODE_LENGTH.'}$/', $code) === 1 ? $code : null;
    }

    /** The account a code belongs to, if it can still refer people. */
    public function referrerFor(mixed $code): ?User
    {
        if (! $this->policy->enabled()) {
            return null;
        }

        $code = self::normalizeCode($code);

        if ($code === null) {
            return null;
        }

        $referrer = User::query()->where('referral_code', $code)->first();

        if ($referrer === null || $referrer->account_status->blocksProtectedRoutes()) {
            return null;
        }

        return $referrer;
    }

    /**
     * Records that $newUser signed up with $code. Call inside the sign-up
     * transaction, right after the user row is created. Returns null (and
     * changes nothing) when the code doesn't qualify.
     */
    public function attachWithinTransaction(User $newUser, mixed $code, ?Carbon $now = null): ?Referral
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Referrals must be attached inside the sign-up transaction.');
        }

        $referrer = $this->referrerFor($code);

        if ($referrer === null || $referrer->id === $newUser->id) {
            return null;
        }

        $now ??= Carbon::now();

        // Serialize sign-ups on one code so the daily limit can't be
        // overrun by parallel requests.
        User::query()->whereKey($referrer->id)->lockForUpdate()->first();

        $limit = $this->policy->dailySignupLimit();
        $recent = Referral::query()
            ->where('referrer_id', $referrer->id)
            ->where('created_at', '>', $now->copy()->subDay())
            ->count();

        if ($recent >= $limit) {
            return null;
        }

        if (Referral::query()->where('referred_id', $newUser->id)->exists()) {
            return null;
        }

        $days = $this->policy->commissionDays();

        $referral = new Referral;
        $referral->referrer_id = $referrer->id;
        $referral->referred_id = $newUser->id;
        $referral->commission_bps = $this->policy->commissionBasisPoints();
        $referral->commission_ends_at = $days > 0 ? $now->copy()->addDays($days) : null;
        $referral->commission_earned_atomic = 0;
        $referral->created_at = $now;
        $referral->updated_at = $now;
        $referral->save();

        return $referral;
    }

    private function randomCode(): string
    {
        $max = strlen(self::ALPHABET) - 1;
        $code = '';

        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $max)];
        }

        return $code;
    }
}
