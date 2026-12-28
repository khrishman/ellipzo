<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Gateways;

use App\Domain\Wallet\Contracts\DepositGateway;
use App\Domain\Wallet\Data\DepositGatewayResult;
use App\Domain\Wallet\Data\GatewayStart;
use App\Domain\Wallet\Enums\GatewayOutcome;
use App\Domain\Wallet\Models\DepositRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * eSewa ePay v2 (developer.esewa.com.np/pages/Epay-V2).
 *
 * start(): the browser posts a form to eSewa with total_amount,
 * transaction_uuid and product_code signed by HMAC-SHA256 (base64) with
 * the merchant secret. eSewa sends the advertiser back to success_url
 * (with a base64 "data" parameter) or failure_url.
 *
 * check(): the transaction status API, asked server to server with the
 * product code, total amount and our transaction_uuid. The "data" that
 * comes back through the browser is ignored - only this answer counts.
 */
final class EsewaGateway implements DepositGateway
{
    private const array DEFAULT_URLS = [
        'test' => [
            'form' => 'https://rc-epay.esewa.com.np/api/epay/main/v2/form',
            'status' => 'https://uat.esewa.com.np/api/epay/transaction/status/',
        ],
        'live' => [
            'form' => 'https://epay.esewa.com.np/api/epay/main/v2/form',
            'status' => 'https://epay.esewa.com.np/api/epay/transaction/status/',
        ],
    ];

    public function isReady(): bool
    {
        $environment = $this->environment();

        if (! isset(self::DEFAULT_URLS[$environment]) || $this->productCode() === '' || $this->secret() === '') {
            return false;
        }

        // The published test merchant never takes live payments.
        if ($environment === 'live' && $this->productCode() === 'EPAYTEST') {
            return false;
        }

        return ! ($environment === 'test' && GatewaySupport::testModeForbidden());
    }

    public function start(DepositRequest $deposit, string $successUrl, string $failureUrl): GatewayStart
    {
        $total = self::totalAmount($deposit->amount_minor);
        $uuid = $deposit->external_reference;
        $productCode = $this->productCode();

        return new GatewayStart(
            url: $this->url('form'),
            httpMethod: 'POST',
            fields: [
                'amount' => $total,
                'tax_amount' => '0',
                'product_service_charge' => '0',
                'product_delivery_charge' => '0',
                'total_amount' => $total,
                'transaction_uuid' => $uuid,
                'product_code' => $productCode,
                'success_url' => $successUrl,
                'failure_url' => $failureUrl,
                'signed_field_names' => 'total_amount,transaction_uuid,product_code',
                'signature' => self::sign("total_amount={$total},transaction_uuid={$uuid},product_code={$productCode}", $this->secret()),
            ],
        );
    }

    public function check(DepositRequest $deposit): DepositGatewayResult
    {
        try {
            $response = Http::timeout($this->timeout())
                ->acceptJson()
                ->get($this->url('status'), [
                    'product_code' => $this->productCode(),
                    'total_amount' => self::totalAmount($deposit->amount_minor),
                    'transaction_uuid' => $deposit->external_reference,
                ]);
        } catch (Throwable $exception) {
            report($exception);

            return DepositGatewayResult::unknown();
        }

        $body = $response->json();

        if (! $response->successful() || ! is_array($body)) {
            return DepositGatewayResult::unknown();
        }

        $status = GatewaySupport::status($body['status'] ?? null);

        if ($status === null) {
            return DepositGatewayResult::unknown();
        }

        // The answer must be about our merchant account.
        if (isset($body['scd']) && $body['scd'] !== $this->productCode()) {
            return DepositGatewayResult::unknown($status);
        }

        return match ($status) {
            'COMPLETE' => self::completed($body, $status),
            'PENDING', 'AMBIGUOUS' => new DepositGatewayResult(GatewayOutcome::Waiting, $status),
            // NOT_FOUND also covers a payment page the advertiser hasn't
            // finished yet, so it only means "failed" once the payment
            // window has closed.
            'NOT_FOUND' => new DepositGatewayResult(self::expired($deposit) ? GatewayOutcome::Failed : GatewayOutcome::Waiting, $status),
            'CANCELED' => new DepositGatewayResult(GatewayOutcome::Failed, $status),
            'FULL_REFUND', 'PARTIAL_REFUND' => new DepositGatewayResult(GatewayOutcome::NeedsReview, $status),
            default => DepositGatewayResult::unknown($status),
        };
    }

    public static function sign(string $message, string $secret): string
    {
        return base64_encode(hash_hmac('sha256', $message, $secret, true));
    }

    /**
     * Online deposits are whole rupees, so the amount is sent as a plain
     * integer ("5000") - the same text in the signature and status check.
     */
    public static function totalAmount(int $amountMinor): string
    {
        return (string) intdiv($amountMinor, 100);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private static function completed(array $body, string $status): DepositGatewayResult
    {
        $reference = GatewaySupport::reference($body['refId'] ?? null);
        $amount = $body['totalAmount'] ?? null;

        if ($reference === null || ! is_numeric($amount)) {
            return DepositGatewayResult::unknown($status);
        }

        return new DepositGatewayResult(
            GatewayOutcome::Paid,
            $status,
            $reference,
            (int) round(((float) $amount) * 100),
        );
    }

    private static function expired(DepositRequest $deposit): bool
    {
        return $deposit->payment_expires_at === null || $deposit->payment_expires_at->lte(Carbon::now());
    }

    private function url(string $which): string
    {
        $configured = trim((string) config("deposits.gateways.esewa.{$which}_url", ''));

        return $configured !== '' ? $configured : self::DEFAULT_URLS[$this->environment()][$which];
    }

    private function environment(): string
    {
        return (string) config('deposits.gateways.esewa.environment', 'test');
    }

    private function productCode(): string
    {
        return trim((string) config('deposits.gateways.esewa.product_code', ''));
    }

    private function secret(): string
    {
        return (string) config('deposits.gateways.esewa.secret_key', '');
    }

    private function timeout(): int
    {
        return max(1, (int) config('deposits.online.timeout_seconds', 15));
    }
}
