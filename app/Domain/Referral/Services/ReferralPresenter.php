<?php

declare(strict_types=1);

namespace App\Domain\Referral\Services;

use App\Domain\Referral\Models\Referral;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Services\WithdrawalPresenter;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * The props for the user's referrals page.
 */
final class ReferralPresenter
{
    private const int LIST_LIMIT = 100;

    public function __construct(
        private readonly ReferralService $referrals,
        private readonly ReferralPolicy $policy,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function presentForUser(User $user): array
    {
        $enabled = $this->policy->enabled() && ! $user->account_status->blocksProtectedRoutes();
        $code = $enabled ? $this->referrals->codeFor($user) : null;

        $base = Referral::query()->where('referrer_id', $user->id);
        $earnedAtomic = (int) (clone $base)->sum('commission_earned_atomic');

        $now = Carbon::now();
        $rows = (clone $base)
            ->with('referred:id,name')
            ->latest('created_at')
            ->limit(self::LIST_LIMIT)
            ->get()
            ->map(fn (Referral $referral): array => $this->item($referral, $now))
            ->values()
            ->all();

        return [
            'enabled' => $enabled,
            'code' => $code,
            'link' => $code !== null ? route('referrals.visit', ['code' => $code]) : null,
            'commissionPercent' => ReferralPolicy::percentLabel($this->policy->commissionBasisPoints()),
            'commissionDays' => $this->policy->commissionDays(),
            'totals' => [
                'joined' => (clone $base)->count(),
                'earning' => (clone $base)->where('commission_earned_atomic', '>', 0)->count(),
                'earned' => WithdrawalPresenter::money(Money::fromAtomic($earnedAtomic, Currency::USD)),
            ],
            'referrals' => $rows,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function item(Referral $referral, Carbon $now): array
    {
        $status = match (true) {
            $referral->isDisqualified() => 'disqualified',
            $referral->commission_bps <= 0,
            $referral->commission_ends_at !== null && $now->gte($referral->commission_ends_at) => 'ended',
            default => 'earning',
        };

        return [
            'id' => $referral->id,
            'name' => self::shortName($referral->referred?->name),
            'joinedAt' => $referral->created_at->toIso8601String(),
            'commissionPercent' => ReferralPolicy::percentLabel($referral->commission_bps),
            'commissionEndsAt' => $referral->commission_ends_at?->toIso8601String(),
            'earned' => WithdrawalPresenter::money($referral->commissionEarned()),
            'status' => $status,
            'statusLabel' => match ($status) {
                'disqualified' => $referral->disqualified_reason?->label() ?? 'No longer counts',
                'ended' => 'Ended',
                default => 'Earning',
            },
        ];
    }

    /** "Ram Bahadur Karki" -> "Ram K." so the full name isn't shown. */
    private static function shortName(?string $name): string
    {
        $parts = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($parts === []) {
            return 'Ellipzo user';
        }

        $first = $parts[0];
        $last = count($parts) > 1 ? mb_strtoupper(mb_substr($parts[count($parts) - 1], 0, 1)).'.' : '';

        return trim($first.' '.$last);
    }
}
