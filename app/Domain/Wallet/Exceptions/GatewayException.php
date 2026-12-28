<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Exceptions;

use RuntimeException;

/**
 * A payment gateway could not start a payment. The message is for logs
 * only - never shown to the advertiser.
 */
final class GatewayException extends RuntimeException {}
