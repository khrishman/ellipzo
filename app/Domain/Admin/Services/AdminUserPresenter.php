<?php

declare(strict_types=1);

namespace App\Domain\Admin\Services;

use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Referral\Models\Referral;
use App\Domain\Risk\Enums\RiskFlagStatus;
use App\Domain\Risk\Models\RiskFlag;
use App\Domain\Risk\Services\RiskFlagService;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Support\Models\SupportTicket;
use App\Domain\Wallet\Enums\LedgerEntryType;
use App\Domain\Wallet\Enums\WalletAccountType;
use App\Domain\Wallet\Models\DepositRequest;
use App\Domain\Wallet\Models\LedgerEntry;
use App\Domain\Wallet\Models\LedgerTransaction;
use App\Domain\Wallet\Models\WalletAccount;
use App\Domain\Wallet\Models\WithdrawalRequest;
use App\Domain\Wallet\Services\AdminLedgerLabels;
use App\Domain\Wallet\Services\DepositPresenter;
use App\Domain\Wallet\Services\LedgerBalanceReader;
use App\Domain\Wallet\Services\MinorAmount;
use App\Domain\Wallet\Services\PayoutMethodRegistry;
use App\Domain\Wallet\Services\WithdrawalPresenter;
use App\Enums\AccountStatus;
use App\Models\AuditEvent;
use App\Models\Country;
use App\Models\User;
use App\Support\AccountStatusTransitioner;

/**
 * Everything the admin user page shows about one account. Read-only:
 * balances come from LedgerBalanceReader over the user's existing
 * wallet accounts - an account that was never provisioned shows as zero
 * and is not created by viewing the page. Deliberately leaves out the
 * password, remember token, OAuth tokens, date of birth and sessions.
 */
final class AdminUserPresenter
{
    private const int RECENT_LIMIT = 10;

    /** The user-scoped account types, in the order the page lists them. */
    private const array USER_ACCOUNT_TYPES = [
        WalletAccountType::EarningAvailable,
        WalletAccountType::EarningPending,
        WalletAccountType::EarningHeld,
        WalletAccountType::AdvertisingAvailable,
        WalletAccountType::AdvertisingReserved,
    ];

    /** Accounts a staff adjustment may target (mirrors SubmitAdministrativeAdjustmentCommand). */
    public const array ADJUSTABLE_ACCOUNT_TYPES = [
        WalletAccountType::EarningAvailable,
        WalletAccountType::AdvertisingAvailable,
    ];

    public function __construct(
        private readonly LedgerBalanceReader $balances,
        private readonly PayoutMethodRegistry $payoutMethods,
        private readonly DepositPresenter $deposits,
        private readonly AuditLogPresenter $audit,
    ) {}

    /**
     * One row of the users list.
     *
     * @return array<string, mixed>
     */
    public static function summary(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'username' => $user->profile?->username,
            'countryCode' => $user->profile?->country_code,
            'status' => $user->account_status->value,
            'statusLabel' => self::statusLabel($user->account_status),
            'role' => $user->roles->first()?->name,
            'emailVerified' => $user->email_verified_at !== null,
            'joinedAt' => $user->created_at?->toIso8601String(),
        ];
    }

    public static function statusLabel(AccountStatus $status): string
    {
        return ucfirst($status->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(User $user, User $viewer): array
    {
        $user->loadMissing(['profile', 'roles:id,name', 'oauthIdentities']);

        $accounts = WalletAccount::query()
            ->where('user_id', $user->id)
            ->whereIn('account_type', array_map(fn (WalletAccountType $t): string => $t->value, self::USER_ACCOUNT_TYPES))
            ->get()
            ->keyBy(fn (WalletAccount $account): string => $account->account_type->value);

        $isSelf = $user->is($viewer);
        $countryCode = $user->profile?->country_code;

        return [
            'user' => [
                ...self::summary($user),
                'countryName' => $countryCode ? Country::query()->whereKey($countryCode)->value('name') : null,
                'emailVerifiedAt' => $user->email_verified_at?->toIso8601String(),
                'referralCode' => $user->referral_code ?? null,
                'signInMethods' => [
                    ...($user->password !== null ? ['Email and password'] : []),
                    ...$user->oauthIdentities->pluck('provider')->map(fn ($p): string => ucfirst((string) $p))->all(),
                ],
                'isSelf' => $isSelf,
            ],
            'balances' => array_map(fn (WalletAccountType $type): array => [
                'accountType' => $type->value,
                'label' => AdminLedgerLabels::accountTypeLabel($type),
                'amount' => WithdrawalPresenter::money(
                    $accounts->has($type->value)
                        ? $this->balances->currentBalance($accounts->get($type->value))->balance
                        : Money::zero(Currency::USD)
                ),
            ], self::USER_ACCOUNT_TYPES),
            'transactions' => $viewer->can('ledger.view') ? $this->transactions($accounts->pluck('id')->all()) : null,
            'withdrawals' => $this->withdrawals($user),
            'deposits' => $this->depositRows($user),
            'campaigns' => $this->campaigns($user),
            'submissions' => $this->submissions($user),
            'referral' => $this->referral($user),
            'tickets' => $this->tickets($user),
            'audit' => $viewer->can('audit.view') ? $this->auditTrail($user, $accounts->pluck('id')->all()) : null,
            'statusOptions' => array_map(fn (AccountStatus $s): array => [
                'value' => $s->value,
                'label' => self::statusLabel($s),
            ], AccountStatusTransitioner::allowedTargets($user->account_status)),
            'adjustableAccounts' => array_map(fn (WalletAccountType $t): array => [
                'value' => $t->value,
                'label' => AdminLedgerLabels::accountTypeLabel($t),
            ], self::ADJUSTABLE_ACCOUNT_TYPES),
            'can' => [
                'changeStatus' => ! $isSelf && $viewer->can('users.status.manage'),
                'adjustBalance' => ! $isSelf && $viewer->can('ledger.adjust'),
                'viewLedger' => $viewer->can('ledger.view'),
                'moderateCampaigns' => $viewer->can('campaigns.moderate'),
                'viewSupport' => $viewer->can('support.view'),
                'manageStaff' => $viewer->can('staff.manage'),
            ],
            'risk' => $viewer->can(RiskFlagService::PERMISSION) ? [
                'openFlags' => RiskFlag::query()->where('user_id', $user->id)->where('status', RiskFlagStatus::Open->value)->count(),
            ] : null,
        ];
    }

    /**
     * The latest ledger transactions that touched this user's accounts,
     * with only this user's own entries listed under each.
     *
     * @param  list<string>  $accountIds
     * @return list<array<string, mixed>>
     */
    private function transactions(array $accountIds): array
    {
        if ($accountIds === []) {
            return [];
        }

        $transactionIds = LedgerEntry::query()
            ->whereIn('wallet_account_id', $accountIds)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::RECENT_LIMIT * 4)
            ->pluck('ledger_transaction_id')
            ->unique()
            ->take(self::RECENT_LIMIT)
            ->values()
            ->all();

        return LedgerTransaction::query()
            ->whereIn('id', $transactionIds)
            ->with(['entries' => fn ($q) => $q->whereIn('wallet_account_id', $accountIds)->with('walletAccount:id,account_type')])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (LedgerTransaction $tx): array => [
                'id' => $tx->id,
                'typeLabel' => AdminLedgerLabels::transactionTypeLabel($tx->type),
                'description' => $tx->description,
                'createdAt' => $tx->created_at?->toIso8601String(),
                'entries' => $tx->entries->map(fn (LedgerEntry $entry): array => [
                    'accountLabel' => AdminLedgerLabels::accountTypeLabel($entry->walletAccount->account_type),
                    // Every user account type is credit-normal: a credit adds.
                    'sign' => $entry->entry_type === LedgerEntryType::Credit ? '+' : '-',
                    'amount' => WithdrawalPresenter::money(Money::fromAtomic((int) $entry->amount_atomic, Currency::USD)),
                ])->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function withdrawals(User $user): array
    {
        return WithdrawalRequest::query()
            ->where('user_id', $user->id)
            ->latest('created_at')
            ->limit(self::RECENT_LIMIT)
            ->get()
            ->map(fn (WithdrawalRequest $w): array => [
                'id' => $w->id,
                'methodLabel' => $this->payoutMethods->find($w->payout_method)?->label ?? $w->payout_method,
                'amount' => WithdrawalPresenter::money($w->amount()),
                'status' => $w->status->value,
                'statusLabel' => $w->status->label(),
                'createdAt' => $w->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function depositRows(User $user): array
    {
        return DepositRequest::query()
            ->where('user_id', $user->id)
            ->latest('created_at')
            ->limit(self::RECENT_LIMIT)
            ->get()
            ->map(fn (DepositRequest $d): array => [
                'id' => $d->id,
                'methodLabel' => $this->deposits->methodLabel($d),
                'amount' => MinorAmount::format($d->amount_minor),
                'currency' => $d->currency,
                'credited' => $d->credited_amount_atomic !== null
                    ? WithdrawalPresenter::money(Money::fromAtomic((int) $d->credited_amount_atomic, Currency::USD))
                    : null,
                'status' => $d->status->value,
                'statusLabel' => $d->status->label(),
                'createdAt' => $d->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function campaigns(User $user): array
    {
        return Campaign::query()
            ->where('advertiser_id', $user->id)
            ->latest('created_at')
            ->limit(self::RECENT_LIMIT)
            ->get()
            ->map(fn (Campaign $c): array => [
                'id' => $c->id,
                'title' => $c->title,
                'budget' => WithdrawalPresenter::money($c->budget()),
                'status' => $c->status->value,
                'statusLabel' => $c->status->label(),
                'createdAt' => $c->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function submissions(User $user): array
    {
        return CampaignSubmission::query()
            ->where('worker_id', $user->id)
            ->with('campaign:id,title')
            ->latest('created_at')
            ->limit(self::RECENT_LIMIT)
            ->get()
            ->map(fn (CampaignSubmission $s): array => [
                'id' => $s->id,
                'campaignId' => $s->campaign_id,
                'campaignTitle' => $s->campaign?->title,
                'reward' => WithdrawalPresenter::money($s->reward()),
                'status' => $s->status->value,
                'statusLabel' => $s->status->label(),
                'createdAt' => $s->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function referral(User $user): array
    {
        $referredBy = Referral::query()->where('referred_id', $user->id)->with('referrer:id,name,email')->first();
        $made = Referral::query()->where('referrer_id', $user->id);

        return [
            'referredBy' => $referredBy?->referrer ? [
                'id' => $referredBy->referrer->id,
                'name' => $referredBy->referrer->name,
                'email' => $referredBy->referrer->email,
            ] : null,
            'referredCount' => (clone $made)->count(),
            'commissionEarned' => WithdrawalPresenter::money(Money::fromAtomic((int) (clone $made)->sum('commission_earned_atomic'), Currency::USD)),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function tickets(User $user): array
    {
        return SupportTicket::query()
            ->where('user_id', $user->id)
            ->latest('created_at')
            ->limit(self::RECENT_LIMIT)
            ->get()
            ->map(fn (SupportTicket $t): array => [
                'id' => $t->id,
                'subject' => $t->subject,
                'status' => $t->status->value,
                'statusLabel' => $t->status->label(),
                'createdAt' => $t->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * Staff actions on this account: status and role changes (recorded
     * against the user) plus balance adjustments (recorded against their
     * ledger transaction, found by the adjusted account's id).
     *
     * @param  list<string>  $accountIds
     * @return list<array<string, mixed>>
     */
    private function auditTrail(User $user, array $accountIds): array
    {
        return $this->audit->present(
            AuditEvent::query()
                ->where(function ($query) use ($user, $accountIds): void {
                    $query->where(fn ($q) => $q->where('entity_type', 'user')->where('entity_id', $user->id));

                    if ($accountIds !== []) {
                        $query->orWhere(fn ($q) => $q
                            ->where('action', 'ledger.administrative_adjustment')
                            ->whereIn('after_state->target_wallet_account_id', $accountIds));
                    }
                })
                ->with('actor:id,name,email')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(20)
                ->get()
        );
    }
}
