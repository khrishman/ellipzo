<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services;

use App\Domain\Wallet\Contracts\DepositGateway;
use App\Domain\Wallet\Crypto\CryptoNetwork;
use App\Domain\Wallet\Data\DepositMethod;

/**
 * Reads the configurable list of deposit methods. A method that is
 * disabled or not yet set up can't be chosen for a new deposit, but a
 * deposit already made with it can still be approved, rejected or checked
 * with its gateway.
 */
final class DepositMethodRegistry
{
    /**
     * @return array<string, DepositMethod>
     */
    public function all(): array
    {
        $methods = [];

        foreach ((array) config('deposits.methods', []) as $key => $definition) {
            $methods[(string) $key] = DepositMethod::fromConfig((string) $key, (array) $definition);
        }

        return $methods;
    }

    /**
     * Methods an advertiser in this country can use for a new deposit,
     * one way or the other.
     *
     * @return array<string, DepositMethod>
     */
    public function available(?string $countryCode): array
    {
        return array_filter(
            $this->all(),
            fn (DepositMethod $method): bool => $method->availableIn($countryCode) && ($method->acceptsManual() || $this->acceptsOnline($method)),
        );
    }

    /**
     * Keys of every crypto method on a network with this address format
     * (a transaction hash is unique on its chain, whichever coin it
     * moved).
     *
     * @return list<string>
     */
    public function keysInFamily(CryptoNetwork $network): array
    {
        return array_values(array_map(
            fn (DepositMethod $method): string => $method->key,
            array_filter($this->all(), fn (DepositMethod $method): bool => $method->network?->family() === $network->family()),
        ));
    }

    /**
     * Whether an address is one of Ellipzo's own receiving addresses on a
     * network of the same address format.
     */
    public function isOwnAddress(CryptoNetwork $network, string $address): bool
    {
        $address = $network->normaliseAddress($address);

        if ($address === null) {
            return false;
        }

        foreach ($this->all() as $method) {
            if ($method->network?->family() === $network->family()
                && $method->account !== null
                && $method->network->normaliseAddress($method->account) === $address) {
                return true;
            }
        }

        return false;
    }

    public function find(string $key): ?DepositMethod
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * Whether a new online payment can start with this method now: online
     * switched on, the gateway ready, and a rate to quote.
     */
    public function acceptsOnline(DepositMethod $method): bool
    {
        if (! $method->wantsOnline() || $this->quotedRateFor($method) === null) {
            return false;
        }

        return $this->gatewayFor($method)?->isReady() === true;
    }

    /**
     * The gateway class for a method, whether or not online payment is
     * switched on now - a deposit started earlier can still be checked.
     */
    public function gatewayFor(DepositMethod $method): ?DepositGateway
    {
        if ($method->gateway === null) {
            return null;
        }

        $gateway = app($method->gateway);

        return $gateway instanceof DepositGateway ? $gateway : null;
    }

    /**
     * The rate an online deposit with this method is credited at: one USD
     * per coin for a USD-pegged method, otherwise the configured
     * NPR-per-USD rate.
     */
    public function quotedRateFor(DepositMethod $method): ?string
    {
        return $method->usdPegged ? DepositService::PEGGED_RATE : $this->quotedRate();
    }

    /**
     * The configured NPR-per-USD rate as a normalised string, or null when
     * none (or an invalid one) is set.
     */
    public function quotedRate(): ?string
    {
        $configured = config('deposits.npr_per_usd');

        if ($configured === null || trim((string) $configured) === '') {
            return null;
        }

        return DepositService::parseRate((string) $configured)[0] ?? null;
    }
}
