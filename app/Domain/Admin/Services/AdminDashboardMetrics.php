<?php

declare(strict_types=1);

namespace App\Domain\Admin\Services;

use App\Domain\Campaign\Enums\CampaignStatus;
use App\Domain\Campaign\Enums\SubmissionStatus;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Support\Enums\TicketStatus;
use App\Domain\Support\Models\SupportTicket;
use App\Domain\Wallet\Enums\DepositStatus;
use App\Domain\Wallet\Enums\LedgerEntryType;
use App\Domain\Wallet\Enums\WalletAccountType;
use App\Domain\Wallet\Enums\WithdrawalStatus;
use App\Domain\Wallet\Models\DepositRequest;
use App\Domain\Wallet\Models\WithdrawalRequest;
use App\Domain\Wallet\Services\AdminLedgerLabels;
use App\Domain\Wallet\Services\WithdrawalPresenter;
use App\Enums\AccountStatus;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Read-only numbers for the admin overview. Every figure is counted or
 * summed straight from the tables that own it - nothing is cached or
 * estimated - and money totals are folded from ledger_entries the same
 * way LedgerBalanceCalculator folds a single account (credits minus
 * debits for credit-normal accounts). Nothing here writes anything.
 */
final class AdminDashboardMetrics
{
    /** Account types whose totals the overview shows, in display order. */
    private const array BALANCE_TYPES = [
        WalletAccountType::EarningAvailable,
        WalletAccountType::EarningPending,
        WalletAccountType::EarningHeld,
        WalletAccountType::AdvertisingAvailable,
        WalletAccountType::AdvertisingReserved,
        WalletAccountType::PlatformFee,
    ];

    /**
     * @return array<string, mixed>
     */
    public function users(): array
    {
        $now = Carbon::now('UTC');

        $byStatus = User::query()
            ->select('account_status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('account_status')
            ->pluck('aggregate', 'account_status');

        $statuses = [];
        foreach (AccountStatus::cases() as $status) {
            $statuses[] = [
                'status' => $status->value,
                'label' => ucfirst($status->value),
                'count' => (int) ($byStatus[$status->value] ?? 0),
            ];
        }

        return [
            'total' => User::query()->count(),
            'newToday' => User::query()->where('created_at', '>=', $now->copy()->startOfDay())->count(),
            'newLast7Days' => User::query()->where('created_at', '>=', $now->copy()->subDays(7))->count(),
            'staff' => DB::table('model_has_roles')->where('model_type', User::class)->distinct('model_id')->count('model_id'),
            'byStatus' => $statuses,
        ];
    }

    /**
     * Work waiting on staff, limited to the queues this viewer can open.
     *
     * @return list<array<string, mixed>>
     */
    public function queues(User $viewer): array
    {
        $queues = [];

        if ($viewer->can('campaigns.moderate')) {
            $queues[] = [
                'key' => 'campaigns',
                'label' => 'Campaigns to review',
                'count' => Campaign::query()->where('status', CampaignStatus::PendingReview->value)->count(),
                'href' => '/admin/campaigns',
            ];
        }

        if ($viewer->can('submissions.moderate')) {
            $queues[] = [
                'key' => 'submissions',
                'label' => 'Task proofs waiting',
                'count' => CampaignSubmission::query()->where('status', SubmissionStatus::Pending->value)->count(),
                'href' => '/admin/submissions',
            ];
        }

        if ($viewer->can('withdrawals.review')) {
            $open = WithdrawalRequest::query()->whereIn('status', [WithdrawalStatus::Pending->value, WithdrawalStatus::Processing->value]);
            $queues[] = [
                'key' => 'payouts',
                'label' => 'Payouts to send',
                'count' => (clone $open)->count(),
                'amount' => WithdrawalPresenter::money(self::usd((int) (clone $open)->sum('amount_atomic'))),
                'href' => '/admin/payouts',
            ];
        }

        if ($viewer->can('deposits.review')) {
            $queues[] = [
                'key' => 'deposits',
                'label' => 'Deposits to check',
                'count' => DepositRequest::query()->whereIn('status', [DepositStatus::Pending->value, DepositStatus::Processing->value])->count(),
                'href' => '/admin/deposits',
            ];
        }

        if ($viewer->can('support.view')) {
            $queues[] = [
                'key' => 'support',
                'label' => 'Support requests open',
                'count' => SupportTicket::query()->where('status', TicketStatus::Open->value)->count(),
                'href' => '/admin/support',
            ];
        }

        return $queues;
    }

    /**
     * Platform-wide money position. Only shown to ledger.view holders.
     *
     * @return array<string, mixed>
     */
    public function money(): array
    {
        $since = Carbon::now('UTC')->subDays(30);

        $balances = $this->balancesByAccountType();

        return [
            'balances' => array_map(fn (WalletAccountType $type): array => [
                'accountType' => $type->value,
                'label' => AdminLedgerLabels::accountTypeLabel($type),
                'amount' => WithdrawalPresenter::money(self::usd($balances[$type->value] ?? 0)),
            ], self::BALANCE_TYPES),
            'paidOutLast30Days' => WithdrawalPresenter::money(self::usd((int) WithdrawalRequest::query()
                ->where('status', WithdrawalStatus::Paid->value)
                ->where('paid_at', '>=', $since)
                ->sum('amount_atomic'))),
            'depositedLast30Days' => WithdrawalPresenter::money(self::usd((int) DepositRequest::query()
                ->where('status', DepositStatus::Approved->value)
                ->where('approved_at', '>=', $since)
                ->sum('credited_amount_atomic'))),
            'activeCampaigns' => Campaign::query()->where('status', CampaignStatus::Active->value)->count(),
        ];
    }

    /**
     * Day-by-day counts for the last $days days (UTC), oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function activity(int $days = 14): array
    {
        $start = Carbon::now('UTC')->startOfDay()->subDays($days - 1);

        $signups = $this->countByDay(User::query()->getQuery(), 'created_at', $start);
        $tasksApproved = $this->countByDay(
            CampaignSubmission::query()->where('status', SubmissionStatus::Approved->value)->getQuery(),
            'reviewed_at',
            $start,
        );
        $campaigns = $this->countByDay(Campaign::query()->getQuery(), 'created_at', $start);

        $rows = [];
        for ($i = 0; $i < $days; $i++) {
            $day = $start->copy()->addDays($i)->toDateString();
            $rows[] = [
                'date' => $day,
                'signups' => $signups[$day] ?? 0,
                'tasksApproved' => $tasksApproved[$day] ?? 0,
                'campaignsCreated' => $campaigns[$day] ?? 0,
            ];
        }

        return $rows;
    }

    /**
     * Net balance per account type across every account of that type.
     *
     * @return array<string, int>
     */
    private function balancesByAccountType(): array
    {
        $rows = DB::table('ledger_entries')
            ->join('wallet_accounts', 'wallet_accounts.id', '=', 'ledger_entries.wallet_account_id')
            ->whereIn('wallet_accounts.account_type', array_map(fn (WalletAccountType $t): string => $t->value, self::BALANCE_TYPES))
            ->groupBy('wallet_accounts.account_type')
            ->select(
                'wallet_accounts.account_type',
                DB::raw("SUM(CASE WHEN ledger_entries.entry_type = '".LedgerEntryType::Credit->value."' THEN ledger_entries.amount_atomic ELSE 0 END) as credits"),
                DB::raw("SUM(CASE WHEN ledger_entries.entry_type = '".LedgerEntryType::Debit->value."' THEN ledger_entries.amount_atomic ELSE 0 END) as debits"),
            )
            ->get();

        $balances = [];
        foreach ($rows as $row) {
            // Every type listed in BALANCE_TYPES is credit-normal.
            $balances[(string) $row->account_type] = (int) $row->credits - (int) $row->debits;
        }

        return $balances;
    }

    /**
     * @return array<string, int>
     */
    private function countByDay(Builder $query, string $column, Carbon $start): array
    {
        return $query
            ->whereNotNull($column)
            ->where($column, '>=', $start)
            ->select(DB::raw("DATE({$column}) as day"), DB::raw('COUNT(*) as aggregate'))
            ->groupBy(DB::raw("DATE({$column})"))
            ->pluck('aggregate', 'day')
            ->map(fn ($count): int => (int) $count)
            ->all();
    }

    private static function usd(int $atomic): Money
    {
        return Money::fromAtomic($atomic, Currency::USD);
    }
}
