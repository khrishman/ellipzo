<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Contracts;

use App\Domain\Wallet\Data\DepositGatewayResult;
use App\Domain\Wallet\Models\DepositRequest;

/**
 * The plug-in point for an automatic deposit method (a payment gateway).
 * Nothing implements this yet: primary deposit methods haven't been
 * chosen. A gateway is named per method in config/deposits.php under
 * "gateway".
 *
 * When one is built, the intended flow is: start() returns the provider's
 * payment page for the deposit; after the advertiser pays, verify() asks
 * the provider server-to-server whether the payment really happened (the
 * browser's return data is never trusted on its own), and only a verified
 * result credits the balance through DepositService.
 */
interface DepositGateway
{
    /**
     * Starts a payment for this deposit and returns the URL to send the
     * advertiser to.
     */
    public function start(DepositRequest $deposit, string $returnUrl): string;

    /**
     * Confirms the payment with the provider.
     *
     * @param  array<string, mixed>  $callback  What the provider sent back, used only to look the payment up.
     */
    public function verify(DepositRequest $deposit, array $callback): DepositGatewayResult;
}
