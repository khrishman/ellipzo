<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Data;

use InvalidArgumentException;

/**
 * Where to send the advertiser to pay. Khalti hands back a payment page
 * to open (GET); eSewa takes a signed form posted from the browser (POST
 * with fields). token is the gateway's id for the payment session, when
 * it gives one (Khalti's pidx, NOWPayments' payment_id).
 *
 * A crypto gateway (NOWPayments) has no page to open: it gives a wallet
 * address and an exact coin amount, shown to the advertiser on the Funds
 * page. Build that with GatewayStart::address().
 */
final readonly class GatewayStart
{
    /**
     * @param  'GET'|'POST'  $httpMethod
     * @param  array<string, string>  $fields
     */
    public function __construct(
        public string $url,
        public string $httpMethod = 'GET',
        public array $fields = [],
        public ?string $token = null,
        public ?\DateTimeInterface $expiresAt = null,
        public ?string $payAddress = null,
        public ?string $payAmount = null,
    ) {
        if ($payAddress !== null) {
            if ($url !== '' || $payAmount === null || preg_match('/^\d{1,12}(?:\.\d{1,18})?$/', $payAmount) !== 1) {
                throw new InvalidArgumentException('A pay-to-address start needs an amount and no page.');
            }

            return;
        }

        if (! in_array($httpMethod, ['GET', 'POST'], true)) {
            throw new InvalidArgumentException('A gateway redirect is GET or POST.');
        }

        if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new InvalidArgumentException('A gateway payment page must be https.');
        }
    }

    public static function address(string $payAddress, string $payAmount, ?string $token = null, ?\DateTimeInterface $expiresAt = null): self
    {
        return new self(url: '', token: $token, expiresAt: $expiresAt, payAddress: $payAddress, payAmount: $payAmount);
    }

    public function isAddress(): bool
    {
        return $this->payAddress !== null;
    }

    public function isForm(): bool
    {
        return $this->httpMethod === 'POST';
    }
}
