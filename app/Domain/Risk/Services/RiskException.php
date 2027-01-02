<?php

declare(strict_types=1);

namespace App\Domain\Risk\Services;

use RuntimeException;

final class RiskException extends RuntimeException
{
    public static function notPermitted(): self
    {
        return new self('You do not have permission to review this account.');
    }

    public static function ownAccount(): self
    {
        return new self('You cannot review flags on your own account.');
    }

    public static function alreadyReviewed(): self
    {
        return new self('This flag has already been reviewed.');
    }

    public static function invalidNote(): self
    {
        return new self('Add a short note (up to 255 characters) saying what you checked.');
    }
}
