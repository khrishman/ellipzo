<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Data;

use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;

final readonly class WithdrawalLimits
{
    public function __construct(
        public Money $minimum,
        public Money $maximumPerRequest,
        public Money $daily,
        public Money $rolling30Days,
    ) {}

    public static function fromConfig(): self
    {
        $read = fn (string $key): Money => Money::fromDecimalString((string) config("payouts.limits.{$key}"), Currency::USD);

        return new self(
            minimum: $read('minimum'),
            maximumPerRequest: $read('maximum_per_request'),
            daily: $read('daily'),
            rolling30Days: $read('rolling_30_days'),
        );
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'minimum' => $this->minimum->toDecimalString(),
            'maximumPerRequest' => $this->maximumPerRequest->toDecimalString(),
            'daily' => $this->daily->toDecimalString(),
            'rolling30Days' => $this->rolling30Days->toDecimalString(),
            'currency' => Currency::USD->value,
        ];
    }
}
