<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Data;

/**
 * One payout to send: which withdrawal it is for (sent as the provider's
 * unique_external_id), the provider's coin code, the destination address
 * and the exact coin amount as a decimal string.
 */
final readonly class ProviderPayoutLine
{
    public function __construct(
        public string $withdrawalId,
        public string $currency,
        public string $address,
        public string $amount,
    ) {}
}
