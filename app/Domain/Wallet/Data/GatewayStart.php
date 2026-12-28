<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Data;

use InvalidArgumentException;

/**
 * Where to send the advertiser to pay. Khalti hands back a payment page
 * to open (GET); eSewa takes a signed form posted from the browser (POST
 * with fields). token is the gateway's id for the payment session, when
 * it gives one (Khalti's pidx).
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
    ) {
        if (! in_array($httpMethod, ['GET', 'POST'], true)) {
            throw new InvalidArgumentException('A gateway redirect is GET or POST.');
        }

        if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new InvalidArgumentException('A gateway payment page must be https.');
        }
    }

    public function isForm(): bool
    {
        return $this->httpMethod === 'POST';
    }
}
