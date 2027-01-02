<?php

declare(strict_types=1);

namespace App\Domain\Risk\Enums;

enum RiskFlagKind: string
{
    case SharedDevice = 'shared_device';
    case SharedIp = 'shared_ip';
    case SharedPayoutAccount = 'shared_payout_account';
    case Proxy = 'proxy';
    case CountryMismatch = 'country_mismatch';

    public function label(): string
    {
        return match ($this) {
            self::SharedDevice => 'Shared device',
            self::SharedIp => 'Shared IP address',
            self::SharedPayoutAccount => 'Shared payout account',
            self::Proxy => 'VPN or proxy',
            self::CountryMismatch => 'Country does not match',
        };
    }

    /** Whether this kind pauses the account's withdrawals (config risk.hold_withdrawals_for). */
    public function holdsWithdrawals(): bool
    {
        return in_array($this->value, (array) config('risk.hold_withdrawals_for', []), true);
    }
}
