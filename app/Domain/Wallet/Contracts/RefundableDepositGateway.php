<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Contracts;

use App\Domain\Wallet\Data\GatewayReturn;
use App\Domain\Wallet\Models\DepositRequest;

/**
 * A deposit gateway whose payments can come back after they were credited:
 * card payments, which the advertiser's bank can charge back and which
 * Ellipzo can refund from the provider's dashboard. The card provider is
 * chosen in config/deposits.php (deposits.card_providers), so another
 * provider only needs a class implementing this interface.
 *
 * returns() asks the provider, server to server, about every refund and
 * chargeback on one credited deposit. It returns null when the provider
 * couldn't be asked, so nothing is changed and the next check tries again.
 * What a webhook body says is never used: DepositReturnService only acts
 * on this answer.
 */
interface RefundableDepositGateway extends DepositGateway
{
    /**
     * @return list<GatewayReturn>|null
     */
    public function returns(DepositRequest $deposit): ?array;
}
