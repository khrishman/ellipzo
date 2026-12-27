<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Data;

/**
 * What a DepositGateway learned from its provider about one payment.
 * amountMinor is in the provider's currency minor unit (paisa for NPR).
 */
final readonly class DepositGatewayResult
{
    public function __construct(
        public bool $paid,
        public ?string $reference = null,
        public ?int $amountMinor = null,
        public ?string $currency = null,
    ) {}
}
