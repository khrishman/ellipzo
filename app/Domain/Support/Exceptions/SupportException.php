<?php

declare(strict_types=1);

namespace App\Domain\Support\Exceptions;

use App\Domain\Support\Enums\SupportErrorCode;
use RuntimeException;
use Throwable;

/**
 * Every refusal from SupportService. The message is the reason's own
 * static, user-safe text - see SupportErrorCode::message().
 */
final class SupportException extends RuntimeException
{
    public function __construct(public readonly SupportErrorCode $reason, ?Throwable $previous = null)
    {
        parent::__construct($reason->message(), 0, $previous);
    }

    public static function because(SupportErrorCode $reason, ?Throwable $previous = null): self
    {
        return new self($reason, $previous);
    }
}
