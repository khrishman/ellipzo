<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Data;

use App\Domain\Shared\Exceptions\MoneyExceptionInterface;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Crypto\CryptoNetwork;
use App\Domain\Wallet\Enums\PayoutMode;
use InvalidArgumentException;

/**
 * One configured payout method (config/payouts.php). Validated on
 * construction so a typo in config fails loudly at boot of the first
 * withdrawal action rather than producing a half-working method.
 *
 * A crypto method names its network: the destination is then a wallet
 * address checked for that network, and the payout currency is the coin
 * sent (USDT, USDC). The ledger itself always stays USD.
 */
final readonly class PayoutMethod
{
    public Money $fee;

    public function __construct(
        public string $key,
        public string $label,
        public PayoutMode $mode,
        public bool $enabled,
        public string $destinationLabel,
        public string $destinationPattern,
        public string $payoutCurrency,
        public ?CryptoNetwork $network = null,
        public int $payoutDecimals = 2,
        public CountryRule $countries = new CountryRule,
        public ?Money $minimum = null,
        ?Money $fee = null,
        public ?Money $feeFreeFrom = null,
        public ?string $provider = null,
        public ?string $providerCurrency = null,
    ) {
        if (preg_match('/^[a-z0-9_-]{1,40}$/', $key) !== 1) {
            throw new InvalidArgumentException('Payout method keys must be 1-40 lowercase letters, digits, dashes or underscores.');
        }

        if (@preg_match($destinationPattern, '') === false) {
            throw new InvalidArgumentException("Payout method [{$key}] has an invalid destination pattern.");
        }

        if (preg_match('/^[A-Z][A-Z0-9]{2,9}$/', $payoutCurrency) !== 1) {
            throw new InvalidArgumentException("Payout method [{$key}] needs a payout currency code of 3 to 10 capital letters or digits.");
        }

        if ($payoutDecimals < 0 || $payoutDecimals > 8) {
            throw new InvalidArgumentException("Payout method [{$key}] payout decimals must be 0 to 8.");
        }

        $this->fee = $fee ?? Money::zero(Currency::USD);

        if ($this->fee->isNegative()) {
            throw new InvalidArgumentException("Payout method [{$key}] fee cannot be negative.");
        }

        if ($provider !== null && ($network === null || $providerCurrency === null || preg_match('/^[a-z0-9]{2,20}$/', $providerCurrency) !== 1)) {
            throw new InvalidArgumentException("Payout method [{$key}] can only use a payout provider for a crypto network, with the provider's coin code.");
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(string $key, array $config): self
    {
        $network = isset($config['network']) && $config['network'] !== '' && $config['network'] !== null
            ? CryptoNetwork::tryFrom((string) $config['network'])
            : null;

        if (isset($config['network']) && $config['network'] !== '' && $config['network'] !== null && $network === null) {
            throw new InvalidArgumentException("Payout method [{$key}] has an unknown network [{$config['network']}].");
        }

        return new self(
            key: $key,
            label: (string) ($config['label'] ?? $key),
            mode: PayoutMode::from((string) ($config['mode'] ?? '')),
            enabled: (bool) ($config['enabled'] ?? false),
            destinationLabel: (string) ($config['destination_label'] ?? ($network !== null ? 'Wallet address' : 'Payout account')),
            destinationPattern: (string) ($config['destination_pattern'] ?? '/^.{1,100}$/'),
            payoutCurrency: (string) ($config['payout_currency'] ?? 'USD'),
            network: $network,
            payoutDecimals: (int) ($config['payout_decimals'] ?? ($network !== null ? 6 : 2)),
            countries: CountryRule::fromConfig($config['countries'] ?? null, $config['except_countries'] ?? null, "Payout method [{$key}]"),
            minimum: self::usd($config['minimum_usd'] ?? null, $key, 'minimum_usd'),
            fee: self::usd($config['fee_usd'] ?? null, $key, 'fee_usd'),
            feeFreeFrom: self::usd($config['fee_free_from_usd'] ?? null, $key, 'fee_free_from_usd'),
            provider: self::optional($config['provider'] ?? null),
            providerCurrency: self::optional($config['provider_currency'] ?? null),
        );
    }

    public function isCrypto(): bool
    {
        return $this->network !== null;
    }

    public function availableIn(?string $countryCode): bool
    {
        return $this->enabled && $this->countries->allows($countryCode);
    }

    public function acceptsDestination(string $destination): bool
    {
        return $this->normaliseDestination($destination) !== null;
    }

    /**
     * The destination in the form it is stored and compared in, or null
     * when it isn't valid for this method.
     */
    public function normaliseDestination(string $destination): ?string
    {
        $destination = trim($destination);

        if ($destination === '' || strlen($destination) > 100) {
            return null;
        }

        if ($this->network !== null) {
            return $this->network->normaliseAddress($destination);
        }

        return preg_match($this->destinationPattern, $destination) === 1 ? $destination : null;
    }

    /**
     * The staff-entered proof of payment in standard form: for crypto the
     * transaction hash of the transfer (so the same hash can't close two
     * withdrawals, however it was typed), otherwise the provider's
     * reference as typed. Null when it can't be valid.
     */
    public function normaliseReference(string $reference): ?string
    {
        $reference = trim($reference);

        if ($reference === '' || strlen($reference) > 100 || preg_match('/[\x00-\x1F\x7F]/', $reference) === 1) {
            return null;
        }

        return $this->network !== null ? $this->network->normaliseTransactionHash($reference) : $reference;
    }

    /**
     * Payout accounts are compared within this scope to spot one account
     * shared by several Ellipzo users. For crypto that is the address
     * format, not the method: the same BEP20 address used for USDT and for
     * USDC is one wallet.
     */
    public function accountScope(): string
    {
        return $this->network !== null ? 'crypto-'.$this->network->family() : $this->key;
    }

    /**
     * The flat fee kept from a withdrawal of this amount. Zero from
     * fee_free_from_usd upwards when that is set.
     */
    public function feeFor(Money $amount): Money
    {
        if ($this->feeFreeFrom !== null && $amount->isGreaterThanOrEqualTo($this->feeFreeFrom)) {
            return Money::zero(Currency::USD);
        }

        return $this->fee;
    }

    /**
     * The provider clearing account the paid-out money is booked against.
     */
    public function clearingAccountIdentifier(): string
    {
        return 'payout-'.$this->key;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'mode' => $this->mode->value,
            'destinationLabel' => $this->destinationLabel,
            'payoutCurrency' => $this->payoutCurrency,
            'network' => $this->network?->value,
            'networkLabel' => $this->network?->label(),
            'destinationHint' => $this->network?->addressHint(),
            'minimum' => $this->minimum?->toDecimalString(),
            'fee' => $this->fee->toDecimalString(),
            'feeFreeFrom' => $this->feeFreeFrom?->toDecimalString(),
        ];
    }

    private static function optional(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }

    private static function usd(mixed $value, string $key, string $field): ?Money
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        try {
            $money = Money::fromDecimalString(trim((string) $value), Currency::USD);
        } catch (MoneyExceptionInterface $exception) {
            throw new InvalidArgumentException("Payout method [{$key}] {$field} must be a USD amount like 5 or 0.50.", previous: $exception);
        }

        if ($money->atomic() % 10_000 !== 0) {
            throw new InvalidArgumentException("Payout method [{$key}] {$field} must be whole cents.");
        }

        return $money;
    }
}
