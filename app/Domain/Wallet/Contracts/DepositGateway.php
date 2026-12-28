<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Contracts;

use App\Domain\Wallet\Data\DepositGatewayResult;
use App\Domain\Wallet\Data\GatewayStart;
use App\Domain\Wallet\Models\DepositRequest;

/**
 * One payment gateway for online deposits (eSewa ePay, Khalti web
 * checkout). Named per method in config/deposits.php under "gateway".
 *
 * start() sends the advertiser to the gateway's own payment page. check()
 * asks the gateway, server to server, what happened to the payment. What
 * the browser brings back on the return URL is never trusted: only a
 * check() result can credit a balance, and only through DepositService.
 */
interface DepositGateway
{
    /**
     * Whether the gateway has what it needs to take real payments now:
     * keys set, a known environment, and never a test environment on a
     * production server (test payments are not real money).
     */
    public function isReady(): bool;

    /**
     * Opens a payment for this deposit. Throws GatewayException when the
     * gateway can't be reached or refuses.
     */
    public function start(DepositRequest $deposit, string $successUrl, string $failureUrl): GatewayStart;

    /**
     * Asks the gateway what happened to this deposit's payment. Never
     * throws for gateway or network trouble - that comes back as
     * GatewayOutcome::Unknown so the next check can try again.
     */
    public function check(DepositRequest $deposit): DepositGatewayResult;
}
