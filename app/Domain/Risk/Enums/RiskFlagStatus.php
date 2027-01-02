<?php

declare(strict_types=1);

namespace App\Domain\Risk\Enums;

enum RiskFlagStatus: string
{
    case Open = 'open';
    case Cleared = 'cleared';
    case Confirmed = 'confirmed';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Needs review',
            self::Cleared => 'Cleared',
            self::Confirmed => 'Confirmed',
        };
    }
}
