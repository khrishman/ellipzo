<?php

declare(strict_types=1);

namespace App\Domain\Risk\Services;

use App\Domain\Risk\Enums\RiskFlagKind;
use App\Domain\Risk\Models\RiskSignal;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Looks at a freshly recorded signal and raises flags for staff:
 *
 *  - shared device: another account carried the same device id within
 *    risk.duplicates.device_window_days, or the same browser fingerprint
 *    from the same IP within ip_window_days. Raised on both accounts.
 *  - shared IP: at least ip_min_accounts accounts (this one included)
 *    used the same IP within ip_window_days.
 *  - proxy: the proxy check matched.
 *  - country mismatch: the IP country differs from the profile country.
 */
final class DuplicateAccountDetector
{
    public function __construct(private readonly RiskFlagService $flags) {}

    public function analyse(User $user, RiskSignal $signal): void
    {
        $this->sharedDevice($user, $signal);
        $this->sharedIp($user, $signal);

        if ($signal->proxy_reason !== null && $signal->ip_address !== null) {
            $this->flags->raise($user, RiskFlagKind::Proxy, [
                'ip_address' => $signal->ip_address,
                'proxy_reason' => $signal->proxy_reason,
            ], matchKeys: ['proxy:'.$signal->ip_address]);
        }

        $stated = $user->profile()->value('country_code');

        if ($signal->ip_country !== null && is_string($stated) && $stated !== '' && strtoupper($stated) !== $signal->ip_country) {
            $this->flags->raise($user, RiskFlagKind::CountryMismatch, [
                'stated_country' => strtoupper($stated),
                'ip_country' => $signal->ip_country,
                'ip_address' => $signal->ip_address,
            ], matchKeys: ['country:'.strtoupper($stated).'>'.$signal->ip_country]);
        }
    }

    private function sharedDevice(User $user, RiskSignal $signal): void
    {
        $linked = [];

        if ($signal->device_hash !== null) {
            $since = Carbon::now()->subDays(max(1, (int) config('risk.duplicates.device_window_days', 90)));

            $linked = $this->otherUsers($user, $since, fn ($q) => $q->where('device_hash', $signal->device_hash));
        }

        if ($signal->fingerprint_hash !== null && $signal->ip_address !== null) {
            $since = Carbon::now()->subDays(max(1, (int) config('risk.duplicates.ip_window_days', 30)));

            $linked = [...$linked, ...$this->otherUsers($user, $since, fn ($q) => $q
                ->where('fingerprint_hash', $signal->fingerprint_hash)
                ->where('ip_address', $signal->ip_address))];
        }

        $linked = array_values(array_unique($linked));

        if ($linked === []) {
            return;
        }

        $this->flags->raise($user, RiskFlagKind::SharedDevice, [], $linked, self::userKeys($linked));

        // The older account is just as much part of it: flag it too, so
        // its withdrawals are checked as well.
        $cap = max(1, (int) config('risk.duplicates.max_linked_accounts', 50));

        foreach (User::query()->whereKey(array_slice($linked, 0, $cap))->get() as $other) {
            $this->flags->raise($other, RiskFlagKind::SharedDevice, [], [$user->id], self::userKeys([$user->id]));
        }
    }

    private function sharedIp(User $user, RiskSignal $signal): void
    {
        if ($signal->ip_address === null) {
            return;
        }

        $since = Carbon::now()->subDays(max(1, (int) config('risk.duplicates.ip_window_days', 30)));
        $linked = $this->otherUsers($user, $since, fn ($q) => $q->where('ip_address', $signal->ip_address));

        if (count($linked) + 1 < max(2, (int) config('risk.duplicates.ip_min_accounts', 3))) {
            return;
        }

        $this->flags->raise($user, RiskFlagKind::SharedIp, ['ip_address' => $signal->ip_address], $linked, self::userKeys($linked));
    }

    /**
     * @param  callable(Builder<RiskSignal>): mixed  $where
     * @return list<int>
     */
    private function otherUsers(User $user, Carbon $since, callable $where): array
    {
        $cap = max(1, (int) config('risk.duplicates.max_linked_accounts', 50));

        $query = RiskSignal::query()
            ->where('user_id', '!=', $user->id)
            ->where('created_at', '>=', $since);

        $where($query);

        return $query->distinct()->orderBy('user_id')->limit($cap)->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * @param  list<int>  $userIds
     * @return list<string>
     */
    private static function userKeys(array $userIds): array
    {
        return array_map(fn (int $id): string => 'user:'.$id, $userIds);
    }
}
