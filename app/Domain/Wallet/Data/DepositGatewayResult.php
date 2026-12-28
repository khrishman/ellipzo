<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Data;

use App\Domain\Wallet\Enums\GatewayOutcome;

/**
 * What a DepositGateway learned from its provider about one payment.
 * amountMinor is in the provider's currency minor unit (paisa for NPR).
 * providerStatus is the gateway's own status word, kept for staff.
 */
final readonly class DepositGatewayResult
{
    public function __construct(
        public GatewayOutcome $outcome,
        public ?string $providerStatus = null,
        public ?string $reference = null,
        public ?int $amountMinor = null,
    ) {}

    public static function unknown(?string $providerStatus = null): self
    {
        return new self(GatewayOutcome::Unknown, $providerStatus);
    }
}
