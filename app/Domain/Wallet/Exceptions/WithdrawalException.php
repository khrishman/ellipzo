<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Exceptions;

use App\Domain\Wallet\Enums\WithdrawalErrorCode;
use RuntimeException;
use Throwable;

/**
 * Every refusal from WithdrawalService. The message is the reason's own
 * static, user-safe text - see WithdrawalErrorCode::message().
 */
final class WithdrawalException extends RuntimeException
{
    public function __construct(public readonly WithdrawalErrorCode $reason, ?Throwable $previous = null)
    {
        parent::__construct($reason->message(), 0, $previous);
    }

    public static function because(WithdrawalErrorCode $reason, ?Throwable $previous = null): self
    {
        return new self($reason, $previous);
    }
}
