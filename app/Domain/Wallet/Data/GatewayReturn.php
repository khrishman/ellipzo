<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Data;

use App\Domain\Wallet\Enums\DepositReturnKind;
use InvalidArgumentException;

/**
 * One refund or chargeback the provider reports on a credited deposit.
 *
 * amountMinor is in the deposit's currency minor unit (US cents for card
 * payments). moneyBack is true when the provider gave the money back to
 * Ellipzo after taking it (a chargeback Ellipzo won). A refund that hasn't
 * gone through, or a dispute that is only an enquiry, is not reported at
 * all: only money that really left Ellipzo's provider balance is.
 */
final readonly class GatewayReturn
{
    public function __construct(
        public DepositReturnKind $kind,
        public string $reference,
        public int $amountMinor,
        public bool $moneyBack = false,
        public ?string $providerStatus = null,
    ) {
        if (preg_match('/^[A-Za-z0-9_-]{3,100}$/', $reference) !== 1) {
            throw new InvalidArgumentException('A provider return needs the provider\'s own id.');
        }

        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('A provider return needs a positive amount.');
        }
    }
}
