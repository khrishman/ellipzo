<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Exceptions;

use App\Domain\Campaign\Enums\CampaignErrorCode;
use RuntimeException;
use Throwable;

final class CampaignException extends RuntimeException
{
    public function __construct(
        public readonly CampaignErrorCode $reason,
        ?Throwable $previous = null,
    ) {
        parent::__construct($reason->message(), 0, $previous);
    }

    public static function because(CampaignErrorCode $reason, ?Throwable $previous = null): self
    {
        return new self($reason, $previous);
    }
}
