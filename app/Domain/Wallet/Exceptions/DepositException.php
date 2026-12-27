<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Exceptions;

use App\Domain\Wallet\Enums\DepositErrorCode;
use RuntimeException;
use Throwable;

/**
 * Every refusal from DepositService. The message is the reason's own
 * static, user-safe text - see DepositErrorCode::message().
 */
final class DepositException extends RuntimeException
{
    public function __construct(public readonly DepositErrorCode $reason, ?Throwable $previous = null)
    {
        parent::__construct($reason->message(), 0, $previous);
    }

    public static function because(DepositErrorCode $reason, ?Throwable $previous = null): self
    {
        return new self($reason, $previous);
    }
}
