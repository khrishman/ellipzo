<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Referral\Models\Referral;
use App\Domain\Referral\Services\ReferralPolicy;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Services\WithdrawalPresenter;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Read-only view of every referral: who invited whom, what each
 * referral has earned, and who invites the most. Needs users.view. No
 * route here changes a referral - disqualification stays automatic
 * (ReferralService), and commissions are only ever paid by the ledger.
 */
final class ReferralAdminController extends Controller
{
    private const int PER_PAGE = 25;

    private const array FILTERS = ['all', 'earning', 'ended', 'disqualified'];

    public function __construct(
        private readonly ReferralPolicy $policy,
    ) {}

    public function index(Request $request): Response
    {
        $now = Carbon::now();
        $filter = $request->query('status');
        $filter = is_string($filter) && in_array($filter, self::FILTERS, true) ? $filter : 'all';
        $search = mb_substr(trim((string) $request->query('q', '')), 0, 100);

        $query = Referral::query()->with(['referrer:id,name,email', 'referred:id,name,email']);
        $this->applyStatus($query, $filter, $now);

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(fn (Builder $q) => $q
                ->whereHas('referrer', fn ($u) => $u->where('name', 'like', $like)->orWhere('email', 'like', $like))
                ->orWhereHas('referred', fn ($u) => $u->where('name', 'like', $like)->orWhere('email', 'like', $like)));
        }

        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('admin/referrals/index', [
            'totals' => $this->totals($now),
            'topReferrers' => $this->topReferrers(),
            'referrals' => $page->getCollection()->map(fn (Referral $r): array => $this->row($r, $now))->values()->all(),
            'pagination' => [
                'currentPage' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
                'total' => $page->total(),
                'previousUrl' => $page->previousPageUrl(),
                'nextUrl' => $page->nextPageUrl(),
            ],
            'filters' => ['status' => $filter, 'q' => $search],
            'statusFilters' => self::FILTERS,
            'program' => [
                'enabled' => $this->policy->enabled(),
                'commissionPercent' => ReferralPolicy::percentLabel($this->policy->commissionBasisPoints()),
                'commissionDays' => $this->policy->commissionDays(),
                'dailySignupLimit' => $this->policy->dailySignupLimit(),
            ],
        ]);
    }

    /**
     * @param  Builder<Referral>  $query
     */
    private function applyStatus(Builder $query, string $filter, Carbon $now): void
    {
        match ($filter) {
            'disqualified' => $query->whereNotNull('disqualified_at'),
            'ended' => $query->whereNull('disqualified_at')->where(fn (Builder $q) => $q
                ->where('commission_bps', '<=', 0)
                ->orWhere(fn (Builder $e) => $e->whereNotNull('commission_ends_at')->where('commission_ends_at', '<=', $now))),
            'earning' => $query->whereNull('disqualified_at')->where('commission_bps', '>', 0)->where(fn (Builder $q) => $q
                ->whereNull('commission_ends_at')
                ->orWhere('commission_ends_at', '>', $now)),
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function totals(Carbon $now): array
    {
        $count = function (string $filter) use ($now): int {
            $query = Referral::query();
            $this->applyStatus($query, $filter, $now);

            return $query->count();
        };

        return [
            'all' => Referral::query()->count(),
            'earning' => $count('earning'),
            'ended' => $count('ended'),
            'disqualified' => $count('disqualified'),
            'commissionPaid' => self::money((int) Referral::query()->sum('commission_earned_atomic')),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function topReferrers(): array
    {
        $rows = Referral::query()
            ->select('referrer_id', DB::raw('COUNT(*) as referred_count'), DB::raw('SUM(commission_earned_atomic) as earned_atomic'))
            ->groupBy('referrer_id')
            ->orderByDesc('referred_count')
            ->orderBy('referrer_id')
            ->limit(10)
            ->get();

        $users = User::query()->whereIn('id', $rows->pluck('referrer_id'))->get(['id', 'name', 'email'])->keyBy('id');

        return $rows->map(fn ($row): array => [
            'id' => (int) $row->referrer_id,
            'name' => $users->get($row->referrer_id)?->name,
            'email' => $users->get($row->referrer_id)?->email,
            'referredCount' => (int) $row->referred_count,
            'earned' => self::money((int) $row->earned_atomic),
        ])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Referral $referral, Carbon $now): array
    {
        $status = match (true) {
            $referral->isDisqualified() => 'disqualified',
            $referral->paysCommissionAt($now) => 'earning',
            default => 'ended',
        };

        return [
            'id' => $referral->id,
            'referrer' => self::person($referral->referrer),
            'referred' => self::person($referral->referred),
            'commissionPercent' => ReferralPolicy::percentLabel($referral->commission_bps),
            'commissionEndsAt' => $referral->commission_ends_at?->toIso8601String(),
            'earned' => WithdrawalPresenter::money($referral->commissionEarned()),
            'status' => $status,
            'statusLabel' => match ($status) {
                'disqualified' => 'Disqualified: '.($referral->disqualified_reason?->value === 'shared_payout_account' ? 'shared payout account' : 'no longer counts'),
                'earning' => 'Earning',
                default => 'Ended',
            },
            'joinedAt' => $referral->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{id: int, name: string, email: string}|null
     */
    private static function person(?User $user): ?array
    {
        return $user ? ['id' => $user->id, 'name' => $user->name, 'email' => $user->email] : null;
    }

    /**
     * @return array<string, string>
     */
    private static function money(int $atomic): array
    {
        return WithdrawalPresenter::money(Money::fromAtomic($atomic, Currency::USD));
    }
}
