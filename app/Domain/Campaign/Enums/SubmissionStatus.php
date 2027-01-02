<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Enums;

/**
 * pending -> approved (reward credited to earning_pending), by a reviewer
 *            or by the scheduler once the review deadline has passed
 * pending -> rejected (slot freed, reason recorded)
 * pending -> revision_requested (sent back once with a note; slot kept)
 * revision_requested -> pending (worker sent new proof)
 * revision_requested -> rejected (worker missed the revision deadline)
 *
 * Approved and rejected are terminal. Only SubmissionService changes a status.
 */
enum SubmissionStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case RevisionRequested = 'revision_requested';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for review',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
            self::RevisionRequested => 'Changes requested',
        };
    }
}
