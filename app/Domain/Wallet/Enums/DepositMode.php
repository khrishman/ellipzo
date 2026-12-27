<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Enums;

/**
 * How a deposit method's money reaches Ellipzo. Manual methods (eSewa and
 * Khalti at launch) are confirmed by finance staff against the merchant
 * wallet. Automatic methods need a DepositGateway implementation, and none
 * exists yet.
 */
enum DepositMode: string
{
    case Automatic = 'automatic';
    case Manual = 'manual';
}
