<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Data;

use App\Domain\Wallet\Contracts\DepositGateway;
use App\Domain\Wallet\Enums\DepositMode;
use InvalidArgumentException;

/**
 * One configured deposit method (config/deposits.php). Validated on
 * construction so a typo in config fails loudly instead of producing a
 * half-working method.
 */
final readonly class DepositMethod
{
    /**
     * @param  class-string<DepositGateway>|null  $gateway
     */
    public function __construct(
        public string $key,
        public string $label,
        public DepositMode $mode,
        public bool $enabled,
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
            mode: DepositMode::from((string) ($config['mode'] ?? '')),
            enabled: (bool) ($config['enabled'] ?? false),
            currency: (string) ($config['currency'] ?? 'NPR'),
            account: $account === '' ? null : $account,
            accountName: (string) ($config['account_name'] ?? 'Ellipzo'),
            referenceLabel: (string) ($config['reference_label'] ?? 'Transaction ID'),
            referencePattern: (string) ($config['reference_pattern'] ?? '/^[A-Za-z0-9-]{6,40}$/'),
            gateway: $gateway,
        );
    }

    /**
     * Whether an advertiser can start a new deposit with this method now.
     * A manual method needs Ellipzo's receiving account so the advertiser
     * knows where to pay. An automatic method needs a gateway, and even
     * then the gateway flow isn't wired into requests yet, so it stays
     * unavailable until it is.
     */
    public function isAvailable(): bool
    {
        if (! $this->enabled) {
            return false;
        }

        return match ($this->mode) {
            DepositMode::Manual => $this->account !== null,
            DepositMode::Automatic => false,
        };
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
     * @return array{key: string, label: string, mode: string, currency: string, account: string|null, accountName: string, referenceLabel: string}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'mode' => $this->mode->value,
            'currency' => $this->currency,
            'account' => $this->account,
            'accountName' => $this->accountName,
            'referenceLabel' => $this->referenceLabel,
        ];
    }
}
