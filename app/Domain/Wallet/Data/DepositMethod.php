<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Data;

use App\Domain\Wallet\Contracts\DepositGateway;
use App\Domain\Wallet\Contracts\RefundableDepositGateway;
use App\Domain\Wallet\Crypto\CryptoNetwork;
use App\Domain\Wallet\Services\MinorAmount;
use InvalidArgumentException;

/**
 * One configured deposit method (config/deposits.php). Validated on
 * construction so a typo in config fails loudly instead of producing a
 * half-working method.
 *
 * A method can be paid by hand (manual: Ellipzo's account is shown and
 * staff confirm the payment) and/or online through its gateway. Whether
 * the online way is really usable also depends on the gateway's keys and
 * the exchange rate, which DepositMethodRegistry checks.
 *
 * A crypto method names its network: the account is then Ellipzo's
 * wallet address on that network, and the manual reference is the
 * transaction hash. A USD-pegged method (USDT, USDC) is credited one USD
 * per coin, so no exchange rate is asked for.
 *
 * A card method (card) is paid online only, on the card provider's own
 * checkout page, in USD. Its gateway must handle refunds and chargebacks
 * (RefundableDepositGateway).
 */
final readonly class DepositMethod
{
    /**
     * @param  class-string<DepositGateway>|null  $gateway
     */
    public function __construct(
        public string $key,
        public string $label,
        public bool $enabled,
        public bool $manualEnabled,
        public bool $onlineEnabled,
        public string $currency,
        public ?string $account,
        public string $accountName,
        public string $referenceLabel,
        public string $referencePattern,
        public ?string $gateway = null,
        public ?CryptoNetwork $network = null,
        public bool $usdPegged = false,
        public CountryRule $countries = new CountryRule,
        public ?int $minimumMinor = null,
        public ?int $maximumMinor = null,
        public ?string $gatewayCurrency = null,
        public bool $card = false,
    ) {
        if (preg_match('/^[a-z0-9_-]{1,40}$/', $key) !== 1) {
            throw new InvalidArgumentException('Deposit method keys must be 1-40 lowercase letters, digits, dashes or underscores.');
        }

        if (@preg_match($referencePattern, '') === false) {
            throw new InvalidArgumentException("Deposit method [{$key}] has an invalid reference pattern.");
        }

        if (preg_match('/^[A-Z][A-Z0-9]{2,9}$/', $currency) !== 1) {
            throw new InvalidArgumentException("Deposit method [{$key}] needs a currency code of 3 to 10 capital letters or digits.");
        }

        if ($network !== null && $account !== null && $network->normaliseAddress($account) === null) {
            throw new InvalidArgumentException("Deposit method [{$key}] account is not a valid {$network->label()} address.");
        }

        if ($gateway !== null && ! is_subclass_of($gateway, DepositGateway::class)) {
            throw new InvalidArgumentException("Deposit method [{$key}] gateway must implement ".DepositGateway::class.'.');
        }

        if ($card && ($manualEnabled || $currency !== 'USD' || ! $usdPegged || $network !== null
            || ($gateway !== null && ! is_subclass_of($gateway, RefundableDepositGateway::class)))) {
            throw new InvalidArgumentException("Card deposit method [{$key}] must be online only, in USD, USD-pegged, with a gateway that implements ".RefundableDepositGateway::class.'.');
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(string $key, array $config): self
    {
        $account = isset($config['account']) ? trim((string) $config['account']) : '';
        $gateway = isset($config['gateway']) && $config['gateway'] !== '' ? (string) $config['gateway'] : null;
        $networkValue = isset($config['network']) ? trim((string) $config['network']) : '';
        $network = $networkValue === '' ? null : CryptoNetwork::tryFrom($networkValue);

        if ($networkValue !== '' && $network === null) {
            throw new InvalidArgumentException("Deposit method [{$key}] has an unknown network [{$networkValue}].");
        }

        if ($network !== null && $account !== '') {
            $account = $network->normaliseAddress($account) ?? $account;
        }

        $gatewayCurrency = isset($config['gateway_currency']) ? trim((string) $config['gateway_currency']) : '';

        return new self(
            key: $key,
            label: (string) ($config['label'] ?? $key),
            enabled: (bool) ($config['enabled'] ?? false),
            manualEnabled: (bool) ($config['manual'] ?? true),
            onlineEnabled: (bool) ($config['online'] ?? false),
            currency: (string) ($config['currency'] ?? 'NPR'),
            account: $account === '' ? null : $account,
            accountName: (string) ($config['account_name'] ?? 'Ellipzo'),
            referenceLabel: (string) ($config['reference_label'] ?? ($network !== null ? 'Transaction hash' : 'Transaction ID')),
            referencePattern: (string) ($config['reference_pattern'] ?? '/^[A-Za-z0-9-]{6,40}$/'),
            gateway: $gateway,
            network: $network,
            usdPegged: (bool) ($config['usd_pegged'] ?? false),
            countries: CountryRule::fromConfig($config['countries'] ?? null, $config['except_countries'] ?? null, "Deposit method [{$key}]"),
            minimumMinor: self::limit($config['minimum'] ?? null, $key, 'minimum'),
            maximumMinor: self::limit($config['maximum_per_request'] ?? null, $key, 'maximum_per_request'),
            gatewayCurrency: $gatewayCurrency === '' ? null : $gatewayCurrency,
            card: (bool) ($config['card'] ?? false),
        );
    }

    /**
     * Whether an advertiser can send a new manual deposit with this
     * method: it needs Ellipzo's receiving account so they know where to
     * pay.
     */
    public function acceptsManual(): bool
    {
        return $this->enabled && $this->manualEnabled && $this->account !== null;
    }

    /**
     * Whether online payment is switched on for this method. The registry
     * adds the checks that need the gateway and the exchange rate.
     */
    public function wantsOnline(): bool
    {
        return $this->enabled && $this->onlineEnabled && $this->gateway !== null;
    }

    public function availableIn(?string $countryCode): bool
    {
        return $this->countries->allows($countryCode);
    }

    public function acceptsReference(string $reference): bool
    {
        return $this->normaliseReference($reference) !== null;
    }

    /**
     * The manual reference in standard form (a crypto transaction hash is
     * lowercased and given its network's prefix, so the same hash always
     * matches), or null when it isn't valid for this method.
     */
    public function normaliseReference(string $reference): ?string
    {
        $reference = trim($reference);

        if ($reference === '' || strlen($reference) > 100) {
            return null;
        }

        if ($this->network !== null) {
            return $this->network->normaliseTransactionHash($reference);
        }

        return preg_match($this->referencePattern, $reference) === 1 ? $reference : null;
    }

    /**
     * The provider clearing account the received money is booked against.
     */
    public function clearingAccountIdentifier(): string
    {
        return 'deposit-'.$this->key;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $manual = $this->acceptsManual();

        return [
            'key' => $this->key,
            'label' => $this->label,
            'currency' => $this->currency,
            'manual' => $manual,
            'account' => $manual ? $this->account : null,
            'accountName' => $this->accountName,
            'referenceLabel' => $this->referenceLabel,
            'network' => $this->network?->value,
            'networkLabel' => $this->network?->label(),
            'usdPegged' => $this->usdPegged,
            'card' => $this->card,
        ];
    }

    private static function limit(mixed $value, string $key, string $field): ?int
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        $minor = MinorAmount::parse((string) $value);

        if ($minor === null) {
            throw new InvalidArgumentException("Deposit method [{$key}] {$field} must be a positive amount.");
        }

        return $minor;
    }
}
