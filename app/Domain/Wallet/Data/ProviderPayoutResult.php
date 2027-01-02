<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Data;

/**
 * A payout provider's view of one batch.
 *
 * @property-read list<ProviderPayoutItem> $items
 */
final readonly class ProviderPayoutResult
{
    /**
     * @param  list<ProviderPayoutItem>  $items
     */
    public function __construct(
        public string $batchId,
        public array $items,
    ) {}

    public function itemFor(string $payoutId): ?ProviderPayoutItem
    {
        foreach ($this->items as $item) {
            if ($item->payoutId === $payoutId) {
                return $item;
            }
        }

        return null;
    }
}
