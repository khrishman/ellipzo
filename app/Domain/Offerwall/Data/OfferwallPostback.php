<?php

declare(strict_types=1);

namespace App\Domain\Offerwall\Data;

/**
 * A signed postback from an offerwall: the provider's own conversion id,
 * Ellipzo's user id, what Ellipzo earns (revenue) and the worker's reward,
 * both in USD atomic units, and whether it reverses an earlier one.
 */
final readonly class OfferwallPostback
{
    public function __construct(
        public string $transactionId,
        public int $userId,
        public int $revenueAtomic,
        public int $rewardAtomic,
        public bool $reversal = false,
        public ?string $offerName = null,
    ) {}
}
