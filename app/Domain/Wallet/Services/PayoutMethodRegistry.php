<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services;

use App\Domain\Wallet\Data\PayoutMethod;

/**
 * Reads the configurable list of payout methods. A method that is
 * disabled in config can no longer be chosen for a new withdrawal, but a
 * withdrawal already requested with it can still be paid or rejected.
 */
final class PayoutMethodRegistry
{
    /**
     * @return array<string, PayoutMethod>
     */
    public function all(): array
    {
        $methods = [];

        foreach ((array) config('payouts.methods', []) as $key => $definition) {
            $methods[(string) $key] = PayoutMethod::fromConfig((string) $key, (array) $definition);
        }

        return $methods;
    }

    /**
     * @return array<string, PayoutMethod>
     */
    public function enabled(): array
    {
        return array_filter($this->all(), fn (PayoutMethod $method): bool => $method->enabled);
    }

    /**
     * Enabled methods offered to a user in this country.
     *
     * @return array<string, PayoutMethod>
     */
    public function availableIn(?string $countryCode): array
    {
        return array_filter($this->all(), fn (PayoutMethod $method): bool => $method->availableIn($countryCode));
    }

    /**
     * Keys of every method (enabled or not) whose payout accounts are
     * compared in this scope - see PayoutMethod::accountScope().
     *
     * @return list<string>
     */
    public function keysInScope(string $scope): array
    {
        return array_values(array_map(
            fn (PayoutMethod $method): string => $method->key,
            array_filter($this->all(), fn (PayoutMethod $method): bool => $method->accountScope() === $scope),
        ));
    }

    public function find(string $key): ?PayoutMethod
    {
        return $this->all()[$key] ?? null;
    }
}
