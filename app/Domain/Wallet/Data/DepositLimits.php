<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Data;

use App\Domain\Wallet\Services\MinorAmount;
use InvalidArgumentException;

/**
 * Per-request deposit limits in the method's currency minor unit (paisa
 * for NPR), plus how many requests one advertiser may have waiting.
 */
final readonly class DepositLimits
{
    public function __construct(
        public int $minimumMinor,
        public int $maximumMinor,
        public int $maxOpenPerUser,
    ) {}

    public static function fromConfig(): self
    {
        $read = function (string $key): int {
            $minor = MinorAmount::parse((string) config("deposits.limits.{$key}"));

            if ($minor === null) {
                throw new InvalidArgumentException("deposits.limits.{$key} must be a positive amount.");
            }

            return $minor;
        };

        return new self(
            minimumMinor: $read('minimum'),
            maximumMinor: $read('maximum_per_request'),
            maxOpenPerUser: max(1, (int) config('deposits.limits.max_open_per_user', 3)),
        );
    }

    /**
     * The global limits with a method's own minimum and maximum (in its
     * currency) put in their place where the method sets them.
     */
    public static function forMethod(DepositMethod $method): self
    {
        $global = self::fromConfig();

        return new self(
            minimumMinor: $method->minimumMinor ?? $global->minimumMinor,
            maximumMinor: $method->maximumMinor ?? $global->maximumMinor,
            maxOpenPerUser: $global->maxOpenPerUser,
        );
    }

    /**
     * @return array{minimum: string, maximumPerRequest: string, maxOpenPerUser: int}
     */
    public function toArray(): array
    {
        return [
            'minimum' => MinorAmount::format($this->minimumMinor),
            'maximumPerRequest' => MinorAmount::format($this->maximumMinor),
            'maxOpenPerUser' => $this->maxOpenPerUser,
        ];
    }
}
