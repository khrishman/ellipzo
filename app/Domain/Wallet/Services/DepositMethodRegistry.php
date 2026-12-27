<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services;

use App\Domain\Wallet\Data\DepositMethod;

/**
 * Reads the configurable list of deposit methods. A method that is
 * disabled or not yet set up can't be chosen for a new deposit, but a
 * deposit already made with it can still be approved or rejected.
 */
final class DepositMethodRegistry
{
    /**
     * @return array<string, DepositMethod>
     */
    public function all(): array
    {
        $methods = [];

        foreach ((array) config('deposits.methods', []) as $key => $definition) {
            $methods[(string) $key] = DepositMethod::fromConfig((string) $key, (array) $definition);
        }

        return $methods;
    }

    /**
     * @return array<string, DepositMethod>
     */
    public function available(): array
    {
        return array_filter($this->all(), fn (DepositMethod $method): bool => $method->isAvailable());
    }

    public function find(string $key): ?DepositMethod
    {
        return $this->all()[$key] ?? null;
    }
}
