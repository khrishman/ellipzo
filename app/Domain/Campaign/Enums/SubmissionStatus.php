<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Enums;

/**
 * pending -> approved (reward credited to earning_pending)
 * pending -> rejected (slot freed, reason recorded)
 *
 * Both outcomes are terminal. Only SubmissionService changes a status.
 */
enum SubmissionStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for review',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
        };
    }
}
