<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Gateways;

use App\Domain\Wallet\Contracts\DepositGateway;
use App\Domain\Wallet\Data\DepositGatewayResult;
use App\Domain\Wallet\Data\GatewayStart;
use App\Domain\Wallet\Enums\GatewayOutcome;
use App\Domain\Wallet\Exceptions\GatewayException;
use App\Domain\Wallet\Models\DepositRequest;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * Khalti web checkout, KPG-2 (docs.khalti.com/khalti-epayment).
 *
 * start(): POST epayment/initiate/ from the server with the merchant's
 * secret key; Khalti answers with a pidx and a payment_url to send the
 * advertiser to. Amounts are in paisa.
 *
 * check(): POST epayment/lookup/ with the pidx saved at start. Only
 * "Completed" counts as paid, as Khalti's docs say. The query string
 * Khalti adds to the return URL is ignored.
 */
final class KhaltiGateway implements DepositGateway
{
    private const array DEFAULT_BASE_URLS = [
        'test' => 'https://dev.khalti.com/api/v2/',
        'live' => 'https://khalti.com/api/v2/',
    ];

    public function isReady(): bool
    {
        $environment = $this->environment();

        if (! isset(self::DEFAULT_BASE_URLS[$environment]) || $this->secret() === '') {
            return false;
        }

        return ! ($environment === 'test' && GatewaySupport::testModeForbidden());
    }

    public function start(DepositRequest $deposit, string $successUrl, string $failureUrl): GatewayStart
    {
        try {
            $response = $this->client()->post('epayment/initiate/', [
                // Khalti returns the advertiser to one URL whatever the
                // outcome; the check decides what happened.
                'return_url' => $successUrl,
                'website_url' => (string) config('app.url'),
                'amount' => $deposit->amount_minor,
                'purchase_order_id' => $deposit->external_reference,
                'purchase_order_name' => 'Ellipzo advertising balance',
            ]);
        } catch (Throwable $exception) {
            throw new GatewayException('Khalti initiate request failed.', previous: $exception);
        }

        $body = $response->json();
        $pidx = is_array($body) ? GatewaySupport::reference($body['pidx'] ?? null) : null;
        $paymentUrl = is_array($body) ? ($body['payment_url'] ?? null) : null;

        if (! $response->successful() || $pidx === null || ! is_string($paymentUrl) || ! self::isKhaltiPage($paymentUrl)) {
            throw new GatewayException('Khalti refused to start the payment (HTTP '.$response->status().').');
        }

        $expiresAt = null;

        if (is_string($body['expires_at'] ?? null)) {
            try {
                $expiresAt = Carbon::parse($body['expires_at']);
            } catch (Throwable) {
                $expiresAt = null;
            }
        }

        try {
            return new GatewayStart(url: $paymentUrl, httpMethod: 'GET', token: $pidx, expiresAt: $expiresAt);
        } catch (InvalidArgumentException $exception) {
            throw new GatewayException('Khalti gave an unusable payment page.', previous: $exception);
        }
    }

    public function check(DepositRequest $deposit): DepositGatewayResult
    {
        if ($deposit->gateway_token === null) {
            return DepositGatewayResult::unknown();
        }

        try {
            $response = $this->client()->post('epayment/lookup/', ['pidx' => $deposit->gateway_token]);
        } catch (Throwable $exception) {
            report($exception);

            return DepositGatewayResult::unknown();
        }

        $body = $response->json();

        // Khalti answers Expired and User canceled with HTTP 400 and a
        // normal body, so read the status for 200 and 400 alike.
        if (! in_array($response->status(), [200, 400], true) || ! is_array($body)) {
            return DepositGatewayResult::unknown();
        }

        $status = GatewaySupport::status($body['status'] ?? null);

        if ($status === null) {
            return DepositGatewayResult::unknown();
        }

        if (isset($body['pidx']) && $body['pidx'] !== $deposit->gateway_token) {
            return DepositGatewayResult::unknown($status);
        }

        return match ($status) {
            'Completed' => self::completed($body, $status),
            'Pending', 'Initiated' => new DepositGatewayResult(GatewayOutcome::Waiting, $status),
            'Expired', 'User canceled' => new DepositGatewayResult(GatewayOutcome::Failed, $status),
            'Refunded', 'Partially Refunded' => new DepositGatewayResult(GatewayOutcome::NeedsReview, $status),
            default => DepositGatewayResult::unknown($status),
        };
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private static function completed(array $body, string $status): DepositGatewayResult
    {
        if (($body['refunded'] ?? false) === true) {
            return new DepositGatewayResult(GatewayOutcome::NeedsReview, $status);
        }

        $reference = GatewaySupport::reference($body['transaction_id'] ?? null);
        $amount = $body['total_amount'] ?? null;

        if ($reference === null || ! is_int($amount)) {
            return DepositGatewayResult::unknown($status);
        }

        return new DepositGatewayResult(GatewayOutcome::Paid, $status, $reference, $amount);
    }

    private static function isKhaltiPage(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return parse_url($url, PHP_URL_SCHEME) === 'https'
            && ($host === 'khalti.com' || str_ends_with($host, '.khalti.com'));
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->timeout(max(1, (int) config('deposits.online.timeout_seconds', 15)))
            ->acceptJson()
            ->asJson()
            ->withHeaders(['Authorization' => 'Key '.$this->secret()]);
    }

    private function baseUrl(): string
    {
        $configured = trim((string) config('deposits.gateways.khalti.base_url', ''));

        return $configured !== '' ? $configured : self::DEFAULT_BASE_URLS[$this->environment()];
    }

    private function environment(): string
    {
        return (string) config('deposits.gateways.khalti.environment', 'test');
    }

    private function secret(): string
    {
        return trim((string) config('deposits.gateways.khalti.secret_key', ''));
    }
}
