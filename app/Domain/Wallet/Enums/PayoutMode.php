<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Enums;

/**
 * How a payout method's money actually leaves Ellipzo. Manual methods
 * (eSewa, Khalti at launch) are paid by a finance operator by hand, who
 * then records the provider's transaction reference. Automatic methods
 * are reserved for a future provider integration - no automatic driver
 * exists yet, so an automatic method still goes through the same staff
 * queue until one is built.
 */
enum PayoutMode: string
{
    case Automatic = 'automatic';
    case Manual = 'manual';
}
