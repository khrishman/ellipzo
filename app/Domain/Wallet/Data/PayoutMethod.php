<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Data;

use App\Domain\Wallet\Enums\PayoutMode;
use InvalidArgumentException;

/**
 * One configured payout method (config/payouts.php). Validated on
 * construction so a typo in config fails loudly at boot of the first
 * withdrawal action rather than producing a half-working method.
 */
final readonly class PayoutMethod
{
    public function __construct(
        public string $key,
        public string $label,
        public PayoutMode $mode,
        public bool $enabled,
        public string $destinationLabel,
        public string $destinationPattern,
        public string $payoutCurrency,
    ) {
        if (preg_match('/^[a-z0-9_-]{1,40}$/', $key) !== 1) {
            throw new InvalidArgumentException('Payout method keys must be 1-40 lowercase letters, digits, dashes or underscores.');
        }

        if (@preg_match($destinationPattern, '') === false) {
            throw new InvalidArgumentException("Payout method [{$key}] has an invalid destination pattern.");
        }

        if (preg_match('/^[A-Z]{3}$/', $payoutCurrency) !== 1) {
            throw new InvalidArgumentException("Payout method [{$key}] needs a three-letter payout currency.");
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(string $key, array $config): self
    {
        return new self(
            key: $key,
            label: (string) ($config['label'] ?? $key),
            mode: PayoutMode::from((string) ($config['mode'] ?? '')),
            enabled: (bool) ($config['enabled'] ?? false),
            destinationLabel: (string) ($config['destination_label'] ?? 'Payout account'),
            destinationPattern: (string) ($config['destination_pattern'] ?? '/^.{1,100}$/'),
            payoutCurrency: (string) ($config['payout_currency'] ?? 'USD'),
        );
    }

    public function acceptsDestination(string $destination): bool
    {
        return strlen($destination) <= 100 && preg_match($this->destinationPattern, $destination) === 1;
    }

    /**
     * The provider clearing account the paid-out money is booked against.
     */
    public function clearingAccountIdentifier(): string
    {
        return 'payout-'.$this->key;
    }

    /**
     * @return array{key: string, label: string, mode: string, destinationLabel: string, payoutCurrency: string}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'mode' => $this->mode->value,
            'destinationLabel' => $this->destinationLabel,
            'payoutCurrency' => $this->payoutCurrency,
        ];
    }
}
