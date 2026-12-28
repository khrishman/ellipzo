<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Services;

use App\Domain\Campaign\Data\PlatformFeeTerms;
use App\Domain\Campaign\Enums\PlatformFeeMode;
use InvalidArgumentException;

/**
 * Reads the current platform fee from config/campaigns.php. A bad value
 * fails loudly instead of silently charging the wrong amount.
 */
final class PlatformFeePolicy
{
    public function current(): PlatformFeeTerms
    {
        $percent = trim((string) config('campaigns.platform_fee_percent', '0'));

        if (preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', $percent, $matches) !== 1) {
            throw new InvalidArgumentException('campaigns.platform_fee_percent must be a number like 10 or 7.5.');
        }

        $basisPoints = ((int) $matches[1]) * 100 + (int) str_pad($matches[2] ?? '', 2, '0');

        $mode = PlatformFeeMode::tryFrom((string) config('campaigns.platform_fee_mode', PlatformFeeMode::OnTop->value));

        if ($mode === null) {
            throw new InvalidArgumentException('campaigns.platform_fee_mode must be on_top or from_reward.');
        }

        return new PlatformFeeTerms($basisPoints, $mode);
    }
}
