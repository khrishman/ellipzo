<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Data;

use App\Domain\Campaign\Enums\PlatformFeeMode;
use App\Domain\Shared\Money\Money;
use InvalidArgumentException;

/**
 * A platform fee rate (in basis points, 100 = 1%) and who pays it.
 *
 * The fee per task is rounded down to the ledger's smallest unit, so
 * Ellipzo never takes more than the stated rate.
 */
final readonly class PlatformFeeTerms
{
    public const int MAX_BASIS_POINTS = 10_000;

    public function __construct(
        public int $basisPoints,
        public PlatformFeeMode $mode,
    ) {
        if ($basisPoints < 0 || $basisPoints > self::MAX_BASIS_POINTS) {
            throw new InvalidArgumentException('The platform fee must be between 0% and 100%.');
        }

        if ($mode === PlatformFeeMode::FromReward && $basisPoints >= self::MAX_BASIS_POINTS) {
            throw new InvalidArgumentException('A fee taken from the reward must be below 100%.');
        }
    }

    public static function none(): self
    {
        return new self(0, PlatformFeeMode::OnTop);
    }

    public function feeFor(Money $reward): Money
    {
        return Money::fromAtomic(intdiv($reward->atomic() * $this->basisPoints, self::MAX_BASIS_POINTS), $reward->currency());
    }

    /** What the worker is credited for one approved task. */
    public function workerAmountFor(Money $reward): Money
    {
        return $this->mode === PlatformFeeMode::FromReward
            ? $reward->subtract($this->feeFor($reward))
            : $reward;
    }

    /** What the advertiser pays for one approved task (worker amount + fee). */
    public function costPerTaskFor(Money $reward): Money
    {
        return $this->workerAmountFor($reward)->add($this->feeFor($reward));
    }

    /** The rate as a percent string with two decimals, e.g. "10.00". */
    public function percent(): string
    {
        return sprintf('%d.%02d', intdiv($this->basisPoints, 100), $this->basisPoints % 100);
    }
}
