<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Enums;

/**
 * What a gateway check means for an online deposit.
 *
 * paid: the gateway confirms the payment is complete.
 * waiting: not finished yet (started, pending) - check again later.
 * failed: the advertiser cancelled, or the payment expired or was never
 * made. Nothing was paid.
 * needs_review: something staff should look at (refunded, or a state the
 * gateway itself calls uncertain).
 * unknown: the gateway couldn't be asked (network, timeout, bad answer).
 */
enum GatewayOutcome: string
{
    case Paid = 'paid';
    case Waiting = 'waiting';
    case Failed = 'failed';
    case NeedsReview = 'needs_review';
    case Unknown = 'unknown';
}
