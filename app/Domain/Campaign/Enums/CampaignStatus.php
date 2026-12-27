<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Enums;

/**
 * draft -> pending_review (advertiser submits)
 * pending_review -> active (staff approve; budget reserved)
 * pending_review -> draft (staff send it back with a note)
 * active <-> paused (advertiser)
 * active | paused -> finished (advertiser, end date passed, or every slot
 * approved; unused budget released)
 *
 * Finished is terminal. Only CampaignService changes a status.
 */
enum CampaignStatus: string
{
    case Draft = 'draft';
    case PendingReview = 'pending_review';
    case Active = 'active';
    case Paused = 'paused';
    case Finished = 'finished';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::PendingReview => 'Waiting for review',
            self::Active => 'Active',
            self::Paused => 'Paused',
            self::Finished => 'Finished',
        };
    }

    /** True once the budget has been reserved on the ledger. */
    public function isFunded(): bool
    {
        return in_array($this, [self::Active, self::Paused, self::Finished], true);
    }
}
