<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Exceptions;

use RuntimeException;

/**
 * A payout batch request whose outcome is unknown: it may or may not have
 * been created at the provider. Nothing can be sent without the batch's
 * 2FA confirmation, so the requests wait until the provider would have
 * cancelled an unconfirmed batch before staff can pay them another way.
 */
final class ProviderPayoutUncertainException extends RuntimeException {}
