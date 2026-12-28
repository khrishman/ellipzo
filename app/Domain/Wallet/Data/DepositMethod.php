<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Data;

use App\Domain\Wallet\Contracts\DepositGateway;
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
    ) {
        if (preg_match('/^[a-z0-9_-]{1,40}$/', $key) !== 1) {
            throw new InvalidArgumentException('Deposit method keys must be 1-40 lowercase letters, digits, dashes or underscores.');
        }

        if (@preg_match($referencePattern, '') === false) {
            throw new InvalidArgumentException("Deposit method [{$key}] has an invalid reference pattern.");
        }

        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException("Deposit method [{$key}] needs a three-letter currency.");
        }

        if ($gateway !== null && ! is_subclass_of($gateway, DepositGateway::class)) {
            throw new InvalidArgumentException("Deposit method [{$key}] gateway must implement ".DepositGateway::class.'.');
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(string $key, array $config): self
    {
        $account = isset($config['account']) ? trim((string) $config['account']) : '';
        $gateway = isset($config['gateway']) && $config['gateway'] !== '' ? (string) $config['gateway'] : null;

        return new self(
            key: $key,
            label: (string) ($config['label'] ?? $key),
            enabled: (bool) ($config['enabled'] ?? false),
            manualEnabled: (bool) ($config['manual'] ?? true),
            onlineEnabled: (bool) ($config['online'] ?? false),
            currency: (string) ($config['currency'] ?? 'NPR'),
            account: $account === '' ? null : $account,
            accountName: (string) ($config['account_name'] ?? 'Ellipzo'),
            referenceLabel: (string) ($config['reference_label'] ?? 'Transaction ID'),
            referencePattern: (string) ($config['reference_pattern'] ?? '/^[A-Za-z0-9-]{6,40}$/'),
            gateway: $gateway,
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

    public function acceptsReference(string $reference): bool
    {
        return strlen($reference) <= 100 && preg_match($this->referencePattern, $reference) === 1;
    }

    /**
     * The provider clearing account the received money is booked against.
     */
    public function clearingAccountIdentifier(): string
    {
        return 'deposit-'.$this->key;
    }

    /**
     * @return array{key: string, label: string, currency: string, manual: bool, account: string|null, accountName: string, referenceLabel: string}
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
        ];
    }
}
