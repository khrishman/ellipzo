<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Enums;

/**
 * Who pays Ellipzo's platform fee on an approved task.
 *
 * OnTop: the advertiser pays reward + fee and the worker gets the full
 * reward. FromReward: the advertiser pays only the reward and the fee is
 * taken out of it, so the worker gets reward - fee.
 */
enum PlatformFeeMode: string
{
    case OnTop = 'on_top';
    case FromReward = 'from_reward';
}
