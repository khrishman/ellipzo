<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Enums;

/**
 * Why money from a credited card deposit went back to the payer: a refund
 * Ellipzo made from the provider's dashboard, or a chargeback the payer's
 * bank opened.
 */
enum DepositReturnKind: string
{
    case Refund = 'refund';
    case Chargeback = 'chargeback';

    public function label(): string
    {
        return match ($this) {
            self::Refund => 'Refund',
            self::Chargeback => 'Chargeback',
        };
    }
}
