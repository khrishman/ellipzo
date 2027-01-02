<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Data;

/**
 * One payout inside a provider batch. status is the provider's word,
 * lowercased (creating, waiting, processing, sending, finished, failed,
 * rejected). hash is the blockchain transaction once sent; amount and
 * currency are what the provider says it sends, so they can be checked
 * against the withdrawal before it is marked paid.
 */
final readonly class ProviderPayoutItem
{
    public function __construct(
        public string $payoutId,
        public ?string $externalId,
        public string $status,
        public ?string $address = null,
        public ?string $currency = null,
        public ?string $amount = null,
        public ?string $hash = null,
        public ?string $error = null,
    ) {}
}
