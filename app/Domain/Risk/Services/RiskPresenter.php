<?php

declare(strict_types=1);

namespace App\Domain\Risk\Services;

use App\Domain\Risk\Enums\RiskFlagKind;
use App\Domain\Risk\Enums\RiskFlagStatus;
use App\Domain\Risk\Models\RiskFlag;
use App\Domain\Risk\Models\RiskSignal;
use App\Domain\Wallet\Enums\WithdrawalStatus;
use App\Domain\Wallet\Models\WithdrawalRequest;
use App\Domain\Wallet\Services\WithdrawalPresenter;
use App\Domain\Wallet\Services\WithdrawalService;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * What the staff Risk pages show. Device ids are shown only as the first
 * characters of their hash: enough to see that two rows match, nothing
 * that identifies the browser outside Ellipzo.
 */
final class RiskPresenter
{
    private const int SIGNAL_LIMIT = 50;

    /** @return array<string, mixed> */
    public static function flag(RiskFlag $flag): array
    {
        return [
            'id' => $flag->id,
            'userId' => $flag->user_id,
            'user' => $flag->relationLoaded('user') && $flag->user !== null ? self::person($flag->user) : null,
            'kind' => $flag->kind->value,
            'kindLabel' => $flag->kind->label(),
            'status' => $flag->status->value,
            'statusLabel' => $flag->status->label(),
            'summary' => $flag->summary,
            'linkedCount' => count($flag->linkedUserIds()),
            'holdsWithdrawals' => $flag->holds_withdrawals,
            'ipAddress' => $flag->details['ip_address'] ?? null,
            'detectedAt' => $flag->detected_at->toIso8601String(),
            'lastSeenAt' => $flag->last_seen_at->toIso8601String(),
            'reviewedBy' => $flag->relationLoaded('reviewer') ? $flag->reviewer?->name : null,
            'reviewedAt' => $flag->reviewed_at?->toIso8601String(),
            'reviewNote' => $flag->review_note,
        ];
    }

    /** @return array{id: int, name: string, email: string, status: string} */
    public static function person(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'status' => $user->account_status->value,
        ];
    }

    /** @return list<array{value: string, label: string}> */
    public static function kindOptions(): array
    {
        return array_map(fn (RiskFlagKind $k): array => ['value' => $k->value, 'label' => $k->label()], RiskFlagKind::cases());
    }

    /** @return array<string, mixed> */
    public static function checks(): array
    {
        return [
            'recording' => (bool) config('risk.enabled', true),
            'proxy' => (string) config('risk.proxy.driver', 'off'),
            'geoip' => (string) config('risk.geoip.driver', 'off'),
            'holdsFor' => array_values(array_map(
                fn (string $kind): string => RiskFlagKind::tryFrom($kind)?->label() ?? $kind,
                (array) config('risk.hold_withdrawals_for', []),
            )),
            'retentionDays' => (int) config('risk.retention_days', 180),
        ];
    }

    /** @return array<string, mixed> */
    public function userDetail(User $user, User $viewer): array
    {
        $flags = RiskFlag::query()
            ->with('reviewer:id,name')
            ->where('user_id', $user->id)
            ->orderByRaw("case when status = 'open' then 0 else 1 end")
            ->orderByDesc('detected_at')
            ->orderByDesc('id')
            ->get();

        $linkedIds = $flags->flatMap(fn (RiskFlag $f): array => $f->linkedUserIds())->unique()->values()->all();

        $openFlagCounts = RiskFlag::query()
            ->whereIn('user_id', $linkedIds)
            ->where('status', RiskFlagStatus::Open->value)
            ->selectRaw('user_id, count(*) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id');

        $linked = User::query()->whereKey($linkedIds)->orderBy('id')->get()
            ->map(fn (User $u): array => [
                ...self::person($u),
                'openFlags' => (int) ($openFlagCounts[$u->id] ?? 0),
                'via' => $flags->filter(fn (RiskFlag $f): bool => in_array($u->id, $f->linkedUserIds(), true))
                    ->map(fn (RiskFlag $f): string => $f->kind->label())->unique()->values()->all(),
            ])->values()->all();

        $withdrawal = WithdrawalRequest::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [WithdrawalStatus::Pending->value, WithdrawalStatus::Processing->value])
            ->first();

        return [
            'user' => [
                ...self::person($user),
                'countryCode' => $user->profile()->value('country_code'),
                'joinedAt' => $user->created_at?->toIso8601String(),
                'twoFactorEnabled' => $user->hasTwoFactorEnabled(),
            ],
            'flags' => $flags->map(fn (RiskFlag $f): array => self::flag($f))->values()->all(),
            'linkedAccounts' => $linked,
            'signals' => $this->signals($user),
            'openWithdrawal' => $withdrawal === null ? null : [
                'id' => $withdrawal->id,
                'amount' => WithdrawalPresenter::money($withdrawal->amount()),
                'held' => $withdrawal->isHeldForReview(),
                'heldByFlags' => $withdrawal->isHeldForReview() && $withdrawal->review_reason === WithdrawalService::ACCOUNT_REVIEW_REASON,
                'reviewReason' => $withdrawal->review_reason,
            ],
            'checks' => self::checks(),
            'can' => [
                'review' => ! $user->is($viewer) && $viewer->can(RiskFlagService::PERMISSION),
                'viewUser' => $viewer->can('users.view'),
                'viewPayouts' => $viewer->can('withdrawals.review'),
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function signals(User $user): array
    {
        /** @var Collection<int, RiskSignal> $rows */
        $rows = RiskSignal::query()
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::SIGNAL_LIMIT)
            ->get();

        return $rows->map(fn (RiskSignal $s): array => [
            'id' => $s->id,
            'event' => $s->event->value,
            'eventLabel' => $s->event->label(),
            'ipAddress' => $s->ip_address,
            'ipCountry' => $s->ip_country,
            'device' => $s->device_hash !== null ? substr($s->device_hash, 0, 8) : null,
            'fingerprint' => $s->fingerprint_hash !== null ? substr($s->fingerprint_hash, 0, 8) : null,
            'userAgent' => $s->user_agent,
            'proxyReason' => $s->proxy_reason,
            'at' => $s->created_at->toIso8601String(),
        ])->values()->all();
    }
}
