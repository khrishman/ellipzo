<?php

declare(strict_types=1);

namespace App\Domain\Risk\Enums;

/** The moments Ellipzo records an IP address and device for fraud checks. */
enum RiskEvent: string
{
    case Registered = 'registered';
    case Login = 'login';
    case TaskSubmitted = 'task_submitted';
    case WithdrawalRequested = 'withdrawal_requested';

    public function label(): string
    {
        return match ($this) {
            self::Registered => 'Signed up',
            self::Login => 'Logged in',
            self::TaskSubmitted => 'Submitted a task',
            self::WithdrawalRequested => 'Asked for a withdrawal',
        };
    }
}
