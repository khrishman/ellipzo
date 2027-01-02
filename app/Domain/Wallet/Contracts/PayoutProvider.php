<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Contracts;

use App\Domain\Wallet\Data\ProviderPayoutLine;
use App\Domain\Wallet\Data\ProviderPayoutResult;
use App\Domain\Wallet\Exceptions\GatewayException;
use App\Domain\Wallet\Exceptions\ProviderPayoutUncertainException;

/**
 * A service that sends crypto payouts from Ellipzo's own balance with it
 * (NOWPayments' payout API). Named per payout method in config/payouts.php
 * under "provider"; ProviderPayoutService is the only caller.
 *
 * Nothing is sent by send() alone: the batch waits until verify() is given
 * the 2FA code a staff member types. status() is how Ellipzo learns what
 * happened - a callback only asks for an early status().
 */
interface PayoutProvider
{
    /**
     * Whether the provider is switched on and has everything it needs.
     */
    public function isReady(): bool;

    /**
     * Creates one batch of payouts. Throws GatewayException when the
     * provider certainly created nothing, and
     * ProviderPayoutUncertainException when it may have (a timeout after
     * sending the request).
     *
     * @param  list<ProviderPayoutLine>  $lines
     *
     * @throws GatewayException
     * @throws ProviderPayoutUncertainException
     */
    public function send(array $lines): ProviderPayoutResult;

    /**
     * Confirms a created batch with its 2FA code. Returns false when the
     * provider says the code is wrong; throws GatewayException when it
     * couldn't be asked.
     */
    public function verify(string $batchId, string $code): bool;

    /**
     * The provider's current view of one batch, or null when it couldn't
     * be asked.
     */
    public function status(string $batchId): ?ProviderPayoutResult;

    /**
     * Ellipzo's available balance with the provider per coin code, or
     * null when it couldn't be asked.
     *
     * @return array<string, string>|null
     */
    public function balances(): ?array;
}
