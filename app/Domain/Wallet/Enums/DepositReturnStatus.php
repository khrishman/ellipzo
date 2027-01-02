<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Enums;

/**
 * collected: the whole amount was taken back from the advertiser's
 * advertising balance.
 * outstanding: the balance didn't hold enough, so part (or all) of it is
 * still owed; Ellipzo takes it as soon as the balance has money again
 * (deposits:collect-returns, or staff pressing "Collect now").
 * restored: the provider gave the money back (a chargeback Ellipzo won),
 * so whatever was taken went back to the advertiser.
 */
enum DepositReturnStatus: string
{
    case Collected = 'collected';
    case Outstanding = 'outstanding';
    case Restored = 'restored';

    public function label(): string
    {
        return match ($this) {
            self::Collected => 'Taken from balance',
            self::Outstanding => 'Still owed',
            self::Restored => 'Money returned',
        };
    }
}
