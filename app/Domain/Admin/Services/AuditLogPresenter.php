<?php

declare(strict_types=1);

namespace App\Domain\Admin\Services;

use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Turns append-only AuditEvent rows into plain rows for the audit log,
 * the overview and a user's own history. before_state/after_state are
 * already allowlisted by whoever recorded them, so they are shown as
 * they were stored - but only scalar values, flattened one level, so a
 * nested structure can never reach the page as raw JSON.
 */
final class AuditLogPresenter
{
    /** Plain-English names for every action the app records today. */
    private const array ACTION_LABELS = [
        'account.status_changed' => 'Account status changed',
        'staff.role_changed' => 'Staff role changed',
        'ledger.administrative_adjustment' => 'Balance adjusted',
        'campaign.approved' => 'Campaign approved',
        'campaign.returned' => 'Campaign sent back',
        'submission.approved' => 'Task proof approved',
        'submission.rejected' => 'Task proof rejected',
        'withdrawal.claimed' => 'Payout claimed',
        'withdrawal.paid' => 'Payout marked paid',
        'withdrawal.rejected' => 'Payout rejected',
        'withdrawal.review_cleared' => 'Payout review cleared',
        'deposit.claimed' => 'Deposit claimed',
        'deposit.approved' => 'Deposit approved',
        'deposit.rejected' => 'Deposit rejected',
        'country.capabilities_changed' => 'Country settings changed',
        'risk_flag.cleared' => 'Fraud flag cleared',
        'risk_flag.confirmed' => 'Fraud flag confirmed',
    ];

    private const array ENTITY_LABELS = [
        'user' => 'User',
        'ledger_transaction' => 'Ledger transaction',
        'campaign' => 'Campaign',
        'campaign_submission' => 'Task proof',
        'withdrawal_request' => 'Payout',
        'deposit_request' => 'Deposit',
        'country' => 'Country',
        'risk_flag' => 'Fraud flag',
    ];

    public static function actionLabel(string $action): string
    {
        return self::ACTION_LABELS[$action] ?? Str::ucfirst(str_replace(['.', '_'], ' ', $action));
    }

    public static function entityLabel(string $entityType): string
    {
        return self::ENTITY_LABELS[$entityType] ?? Str::ucfirst(str_replace('_', ' ', $entityType));
    }

    /**
     * @return array<string, string>
     */
    public static function actionOptions(): array
    {
        return self::ACTION_LABELS;
    }

    /**
     * @return array<string, string>
     */
    public static function entityOptions(): array
    {
        return self::ENTITY_LABELS;
    }

    /**
     * @param  iterable<AuditEvent>  $events
     * @return list<array<string, mixed>>
     */
    public function present(iterable $events): array
    {
        $events = Collection::make($events);

        // One query for every user-type target on the page, never one per row.
        $userIds = $events
            ->filter(fn (AuditEvent $event): bool => $event->entity_type === 'user' && $event->entity_id !== null)
            ->pluck('entity_id')
            ->unique()
            ->values();

        $users = $userIds->isEmpty()
            ? collect()
            : User::query()->whereIn('id', $userIds)->get(['id', 'name', 'email'])->keyBy('id');

        return $events->map(fn (AuditEvent $event): array => [
            'id' => $event->id,
            'action' => $event->action,
            'actionLabel' => self::actionLabel($event->action),
            'actor' => $event->actor ? ['id' => $event->actor->id, 'name' => $event->actor->name, 'email' => $event->actor->email] : null,
            'target' => $this->target($event, $users),
            'changes' => $this->changes($event->before_state ?? [], $event->after_state ?? []),
            'reason' => $event->reason,
            'occurredAt' => $event->created_at?->toIso8601String(),
        ])->values()->all();
    }

    /**
     * @param  Collection<int, User>  $users
     * @return array<string, mixed>
     */
    private function target(AuditEvent $event, Collection $users): array
    {
        $type = $event->entity_type;
        $key = $event->entity_key;
        $label = self::entityLabel($type);

        if ($type === 'user' && $event->entity_id !== null) {
            $user = $users->get($event->entity_id);

            return [
                'type' => $type,
                'typeLabel' => $label,
                'name' => $user?->name ?? 'Deleted user',
                'detail' => $user?->email,
                'href' => $user ? '/admin/users/'.$user->id : null,
            ];
        }

        if ($type === 'country') {
            $code = (string) ($event->after_state['country'] ?? $event->before_state['country'] ?? '');

            return ['type' => $type, 'typeLabel' => $label, 'name' => $code, 'detail' => null, 'href' => null];
        }

        if ($type === 'risk_flag') {
            $flagUser = $event->after_state['user_id'] ?? $event->before_state['user_id'] ?? null;

            return [
                'type' => $type,
                'typeLabel' => $label,
                'name' => $event->entity_id !== null ? '#'.$event->entity_id : null,
                'detail' => isset($event->after_state['kind']) ? str_replace('_', ' ', (string) $event->after_state['kind']) : null,
                'href' => is_numeric($flagUser) ? '/admin/risk/users/'.(int) $flagUser : null,
            ];
        }

        // Some services suffix the key (e.g. "<id>:claim:...") so repeat
        // actions stay unique; the first segment is always the entity's id.
        $id = $key !== null ? explode(':', $key)[0] : null;

        $href = match ($type) {
            'ledger_transaction' => $id ? '/admin/ledger/'.$id : null,
            'campaign' => $id ? '/admin/campaigns/'.$id : null,
            default => null,
        };

        return ['type' => $type, 'typeLabel' => $label, 'name' => $id, 'detail' => null, 'href' => $href];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<array{field: string, before: ?string, after: ?string}>
     */
    private function changes(array $before, array $after): array
    {
        $changes = [];

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $field) {
            $old = self::scalar($before[$field] ?? null);
            $new = self::scalar($after[$field] ?? null);

            if ($old === $new) {
                continue;
            }

            $changes[] = ['field' => (string) $field, 'before' => $old, 'after' => $new];
        }

        return $changes;
    }

    private static function scalar(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'yes' : 'no',
            is_scalar($value) => (string) $value,
            default => null,
        };
    }
}
