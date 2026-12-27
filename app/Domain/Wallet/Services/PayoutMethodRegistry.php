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

    public function find(string $key): ?PayoutMethod
    {
        return $this->all()[$key] ?? null;
    }
}
