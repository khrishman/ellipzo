<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Enums;

/**
 * How one deposit reached Ellipzo. Manual: the advertiser paid Ellipzo's
 * wallet by hand and finance staff confirmed it. Automatic: the advertiser
 * paid on the gateway's own page (eSewa ePay or Khalti web checkout) and
 * the gateway confirmed it server to server. A method can offer both.
 */
enum DepositMode: string
{
    case Automatic = 'automatic';
    case Manual = 'manual';
}
