<?php

declare(strict_types=1);

namespace App\Domain\Risk\Services;

use App\Domain\Risk\Enums\RiskFlagKind;
use App\Domain\Risk\Enums\RiskFlagStatus;
use App\Domain\Risk\Models\RiskFlag;
use App\Domain\Wallet\Services\WithdrawalService;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of risk flags. A flag never bans anyone: it lists the
 * account on /admin/risk, and when its kind is in
 * config('risk.hold_withdrawals_for') it pauses the account's open and
 * future withdrawals until staff clear it.
 */
final class RiskFlagService
{
    public const string PERMISSION = 'risk.review';

    private const string AUDIT_ENTITY_TYPE = 'risk_flag';

    /**
     * Opens a flag, or adds to the one already open for this kind. Does
     * nothing (returns null) when staff already reviewed a flag of this
     * kind for exactly the same things, so clearing two family members
     * who share a laptop doesn't bring the flag straight back.
     *
     * @param  array<string, mixed>  $details
     * @param  list<int>  $linkedUserIds
     * @param  list<string>  $matchKeys
     */
    public function raise(User $user, RiskFlagKind $kind, array $details = [], array $linkedUserIds = [], array $matchKeys = []): ?RiskFlag
    {
        $linkedUserIds = array_values(array_unique(array_filter(array_map('intval', $linkedUserIds), fn (int $id): bool => $id !== $user->id)));
        $matchKeys = array_values(array_unique(array_map('strval', $matchKeys)));
        $cap = max(1, (int) config('risk.duplicates.max_linked_accounts', 50));
        $now = Carbon::now();

        $open = $this->openFlag($user, $kind);

        if ($open !== null) {
            return $this->merge($open, $details, $linkedUserIds, $matchKeys, $cap, $now);
        }

        if ($this->alreadyReviewed($user, $kind, $matchKeys)) {
            return null;
        }

        $linkedUserIds = array_slice($linkedUserIds, 0, $cap);
        $flag = new RiskFlag;
        $flag->forceFill([
            'user_id' => $user->id,
            'kind' => $kind,
            'status' => RiskFlagStatus::Open,
            'summary' => self::summary($kind, count($linkedUserIds), $details),
            'details' => [
                ...$details,
                'linked_user_ids' => $linkedUserIds,
                'match_keys' => array_slice($matchKeys, 0, $cap * 2),
            ],
            'holds_withdrawals' => $kind->holdsWithdrawals(),
            'open_key' => RiskFlag::openKey($user->id, $kind),
            'detected_at' => $now,
            'last_seen_at' => $now,
        ]);

        try {
            $flag->save();
        } catch (UniqueConstraintViolationException) {
            // Raised by a parallel request a moment ago: add to that one.
            $open = $this->openFlag($user, $kind);

            return $open === null ? null : $this->merge($open, $details, $linkedUserIds, $matchKeys, $cap, $now);
        }

        if ($flag->holds_withdrawals) {
            app(WithdrawalService::class)->holdForAccountReview($user);
        }

        return $flag;
    }

    public function hasOpenHold(User $user): bool
    {
        return RiskFlag::query()
            ->where('user_id', $user->id)
            ->where('status', RiskFlagStatus::Open->value)
            ->where('holds_withdrawals', true)
            ->exists();
    }

    public function clear(User $staff, RiskFlag $flag, string $note): RiskFlag
    {
        return $this->resolve($staff, $flag, RiskFlagStatus::Cleared, $note);
    }

    /**
     * Marks the flag as real. The account's withdrawals stay paused; staff
     * reject them or change the account status from the user page.
     */
    public function confirm(User $staff, RiskFlag $flag, string $note): RiskFlag
    {
        return $this->resolve($staff, $flag, RiskFlagStatus::Confirmed, $note);
    }

    private function resolve(User $staff, RiskFlag $flag, RiskFlagStatus $to, string $note): RiskFlag
    {
        if (! $staff->exists || ! $staff->can(self::PERMISSION) || $staff->account_status->blocksProtectedRoutes()) {
            throw RiskException::notPermitted();
        }

        $note = trim($note);

        if ($note === '' || mb_strlen($note) > 255 || preg_match('/[\x00-\x1F\x7F]/', $note) === 1) {
            throw RiskException::invalidNote();
        }

        if ($flag->user_id === $staff->id) {
            throw RiskException::ownAccount();
        }

        $resolved = DB::transaction(function () use ($staff, $flag, $to, $note): RiskFlag {
            /** @var RiskFlag $locked */
            $locked = RiskFlag::query()->whereKey($flag->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== RiskFlagStatus::Open) {
                throw RiskException::alreadyReviewed();
            }

            $locked->forceFill([
                'status' => $to,
                'open_key' => null,
                'reviewed_by' => $staff->id,
                'reviewed_at' => Carbon::now(),
                'review_note' => $note,
            ])->save();

            AuditEvent::record(
                actor: $staff,
                action: $to === RiskFlagStatus::Cleared ? 'risk_flag.cleared' : 'risk_flag.confirmed',
                entityType: self::AUDIT_ENTITY_TYPE,
                entityId: $locked->id,
                before: ['status' => RiskFlagStatus::Open->value, 'kind' => $locked->kind->value, 'user_id' => $locked->user_id],
                after: ['status' => $to->value, 'kind' => $locked->kind->value, 'user_id' => $locked->user_id],
                reason: $note,
            );

            return $locked;
        });

        $user = $resolved->user()->first();

        if ($to === RiskFlagStatus::Cleared && $resolved->holds_withdrawals && $user !== null && ! $this->hasOpenHold($user)) {
            app(WithdrawalService::class)->releaseAccountReviewHold($staff, $user, $note);
        }

        return $resolved;
    }

    /**
     * The one-line staff-facing description shown in the review list.
     *
     * @param  array<string, mixed>  $details
     */
    public static function summary(RiskFlagKind $kind, int $linkedCount, array $details): string
    {
        $others = $linkedCount === 1 ? '1 other account' : "{$linkedCount} other accounts";

        $summary = match ($kind) {
            RiskFlagKind::SharedDevice => "Used the same browser or device as {$others}.",
            RiskFlagKind::SharedIp => "Used the same IP address as {$others}".(isset($details['ip_address']) ? " ({$details['ip_address']})." : '.'),
            RiskFlagKind::SharedPayoutAccount => "Withdrew to the same payout account as {$others}.",
            RiskFlagKind::Proxy => 'Looked like a VPN, proxy or data centre: '.($details['proxy_reason'] ?? 'no reason given').'.',
            RiskFlagKind::CountryMismatch => 'Profile country is '.($details['stated_country'] ?? '?').', but the IP address was in '.($details['ip_country'] ?? '?').'.',
        };

        return mb_substr($summary, 0, 255);
    }

    private function openFlag(User $user, RiskFlagKind $kind): ?RiskFlag
    {
        return RiskFlag::query()->where('open_key', RiskFlag::openKey($user->id, $kind))->first();
    }

    /** @param list<string> $matchKeys */
    private function alreadyReviewed(User $user, RiskFlagKind $kind, array $matchKeys): bool
    {
        $last = RiskFlag::query()
            ->where('user_id', $user->id)
            ->where('kind', $kind->value)
            ->where('status', '!=', RiskFlagStatus::Open->value)
            ->orderByDesc('reviewed_at')
            ->orderByDesc('id')
            ->first();

        if ($last === null) {
            return false;
        }

        return array_diff($matchKeys, $last->matchKeys()) === [];
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  list<int>  $linkedUserIds
     * @param  list<string>  $matchKeys
     */
    private function merge(RiskFlag $flag, array $details, array $linkedUserIds, array $matchKeys, int $cap, Carbon $now): RiskFlag
    {
        $linked = array_slice(array_values(array_unique([...$flag->linkedUserIds(), ...$linkedUserIds])), 0, $cap);
        $keys = array_slice(array_values(array_unique([...$flag->matchKeys(), ...$matchKeys])), 0, $cap * 2);
        $details = [...(array) $flag->details, ...$details];

        $flag->forceFill([
            'summary' => self::summary($flag->kind, count($linked), $details),
            'details' => [...$details, 'linked_user_ids' => $linked, 'match_keys' => $keys],
            'last_seen_at' => $now,
        ])->save();

        return $flag;
    }
}
