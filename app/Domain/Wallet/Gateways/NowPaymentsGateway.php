<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Gateways;

use App\Domain\Wallet\Contracts\DepositGateway;
use App\Domain\Wallet\Data\DepositGatewayResult;
use App\Domain\Wallet\Data\DepositMethod;
use App\Domain\Wallet\Data\GatewayStart;
use App\Domain\Wallet\Enums\GatewayOutcome;
use App\Domain\Wallet\Exceptions\GatewayException;
use App\Domain\Wallet\Models\DepositRequest;
use App\Domain\Wallet\Services\DepositMethodRegistry;
use App\Domain\Wallet\Services\MinorAmount;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * NOWPayments crypto deposits, through its REST API (api.nowpayments.io/v1).
 *
 * start(): POST payment with the deposit's amount priced in USD and the
 * method's coin (gateway_currency, e.g. usdttrc20). NOWPayments gives a
 * payment_id, a one-off wallet address and the exact coin amount to send,
 * which the Funds page shows. The address is checked against the method's
 * network before it is shown.
 *
 * check(): GET payment/{payment_id} with the API key. Only "finished"
 * (the coin arrived and was credited to Ellipzo's NOWPayments balance)
 * counts as paid, and only when the payment's order id, coin and USD price
 * match this deposit. partially_paid and refunded go to staff; expired and
 * failed close the deposit. The signed IPN callback only asks for an early
 * check() - its body is never trusted.
 *
 * The reference used to stop double credits is the payment's incoming
 * transaction hash (payin_hash), in the same standard form as a manual
 * crypto deposit's hash, so one transfer can't be credited online and
 * again by hand.
 */
final class NowPaymentsGateway implements DepositGateway
{
    private const array DEFAULT_BASE_URLS = [
        'sandbox' => 'https://api-sandbox.nowpayments.io/v1/',
        'live' => 'https://api.nowpayments.io/v1/',
    ];

    public function __construct(
        private readonly DepositMethodRegistry $depositMethods,
    ) {}

    public function isReady(): bool
    {
        $environment = $this->environment();

        if (! isset(self::DEFAULT_BASE_URLS[$environment]) || $this->apiKey() === '') {
            return false;
        }

        return ! ($environment === 'sandbox' && GatewaySupport::testModeForbidden());
    }

    public function start(DepositRequest $deposit, string $successUrl, string $failureUrl): GatewayStart
    {
        $method = $this->methodFor($deposit);

        if ($method->gatewayCurrency === null || $method->network === null) {
            throw new GatewayException("Deposit method [{$method->key}] has no NOWPayments coin or network set.");
        }

        $payload = [
            'price_amount' => (float) MinorAmount::format($deposit->amount_minor),
            'price_currency' => 'usd',
            'pay_currency' => $method->gatewayCurrency,
            'order_id' => $deposit->id,
            'order_description' => 'Ellipzo advertising balance',
        ];

        // Only ask for callbacks we can verify.
        if (self::ipnSecret() !== '') {
            $payload['ipn_callback_url'] = route('payments.nowpayments.ipn');
        }

        try {
            $response = $this->client()->post('payment', $payload);
        } catch (Throwable $exception) {
            throw new GatewayException('NOWPayments create payment request failed.', previous: $exception);
        }

        $body = $response->json();

        if (! $response->successful() || ! is_array($body)) {
            throw new GatewayException('NOWPayments refused to start the payment (HTTP '.$response->status().').');
        }

        $paymentId = GatewaySupport::reference($body['payment_id'] ?? null);
        $address = is_string($body['pay_address'] ?? null) ? $method->network->normaliseAddress($body['pay_address']) : null;
        $amount = self::decimal($body['pay_amount'] ?? null);
        $payCurrency = is_string($body['pay_currency'] ?? null) ? strtolower($body['pay_currency']) : null;
        $orderId = $body['order_id'] ?? null;
        $extraId = $body['payin_extra_id'] ?? null;

        // An address on another network, a memo we can't show, or a
        // payment for another order must never be shown to the advertiser.
        if ($paymentId === null
            || $address === null
            || $amount === null
            || $payCurrency !== strtolower($method->gatewayCurrency)
            || ($orderId !== null && (string) $orderId !== $deposit->id)
            || ($extraId !== null && $extraId !== '')
        ) {
            throw new GatewayException('NOWPayments gave an unusable payment.');
        }

        $expiresAt = null;

        if (is_string($body['expiration_estimate_date'] ?? null)) {
            try {
                $expiresAt = Carbon::parse($body['expiration_estimate_date']);
            } catch (Throwable) {
                $expiresAt = null;
            }
        }

        try {
            return GatewayStart::address($address, $amount, $paymentId, $expiresAt);
        } catch (InvalidArgumentException $exception) {
            throw new GatewayException('NOWPayments gave an unusable payment.', previous: $exception);
        }
    }

    public function check(DepositRequest $deposit): DepositGatewayResult
    {
        if ($deposit->gateway_token === null) {
            return DepositGatewayResult::unknown();
        }

        try {
            $method = $this->methodFor($deposit);
            $response = $this->client()->get('payment/'.rawurlencode($deposit->gateway_token));
        } catch (Throwable $exception) {
            report($exception);

            return DepositGatewayResult::unknown();
        }

        $body = $response->json();

        if (! $response->successful() || ! is_array($body)) {
            return DepositGatewayResult::unknown();
        }

        $status = GatewaySupport::status($body['payment_status'] ?? null);

        if ($status === null) {
            return DepositGatewayResult::unknown();
        }

        // The answer must be about this payment and this order.
        if ((string) ($body['payment_id'] ?? '') !== $deposit->gateway_token
            || (isset($body['order_id']) && (string) $body['order_id'] !== $deposit->id)
        ) {
            return DepositGatewayResult::unknown($status);
        }

        return match ($status) {
            'finished' => $this->finished($body, $status, $method),
            'waiting', 'confirming', 'confirmed', 'sending' => new DepositGatewayResult(GatewayOutcome::Waiting, $status),
            'expired', 'failed' => new DepositGatewayResult(GatewayOutcome::Failed, $status),
            'partially_paid', 'refunded' => new DepositGatewayResult(GatewayOutcome::NeedsReview, $status),
            default => DepositGatewayResult::unknown($status),
        };
    }

    /**
     * Whether an IPN body was signed with Ellipzo's IPN secret:
     * HMAC-SHA512 of the body's JSON with its keys sorted, sent in the
     * x-nowpayments-sig header. Nested objects are sorted too; the
     * top-level-only form from NOWPayments' older PHP example is also
     * accepted.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function signatureIsValid(array $payload, string $signature): bool
    {
        $secret = self::ipnSecret();
        $signature = strtolower(trim($signature));

        if ($secret === '' || preg_match('/^[0-9a-f]{128}$/', $signature) !== 1) {
            return false;
        }

        $deep = self::sortKeys($payload, recursive: true);
        $shallow = $payload;
        ksort($shallow);

        foreach ([$deep, $shallow] as $sorted) {
            $json = json_encode($sorted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            if (is_string($json) && hash_equals(hash_hmac('sha512', $json, $secret), $signature)) {
                return true;
            }
        }

        return false;
    }

    public static function ipnSecret(): string
    {
        return trim((string) config('deposits.gateways.nowpayments.ipn_secret', ''));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function finished(array $body, string $status, DepositMethod $method): DepositGatewayResult
    {
        $priceCurrency = is_string($body['price_currency'] ?? null) ? strtolower($body['price_currency']) : null;
        $payCurrency = is_string($body['pay_currency'] ?? null) ? strtolower($body['pay_currency']) : null;
        $price = self::decimal($body['price_amount'] ?? null);
        $priceMinor = $price !== null ? MinorAmount::parse($price) : null;

        if ($priceCurrency !== 'usd' || $priceMinor === null || $payCurrency !== strtolower((string) $method->gatewayCurrency)) {
            return new DepositGatewayResult(GatewayOutcome::NeedsReview, $status);
        }

        $hash = is_string($body['payin_hash'] ?? null) && $method->network !== null
            ? $method->network->normaliseTransactionHash($body['payin_hash'])
            : null;

        $reference = GatewaySupport::reference($hash) ?? GatewaySupport::reference('NP-'.$body['payment_id']);

        if ($reference === null) {
            return DepositGatewayResult::unknown($status);
        }

        return new DepositGatewayResult(GatewayOutcome::Paid, $status, $reference, $priceMinor);
    }

    /**
     * A JSON number or numeric string as a plain decimal string, or null.
     * Up to 18 decimals, because coin amounts can have that many.
     */
    private static function decimal(mixed $value): ?string
    {
        if (is_int($value)) {
            return $value > 0 ? (string) $value : null;
        }

        if (is_float($value)) {
            $value = rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
        }

        if (! is_string($value) || preg_match('/^\d{1,12}(?:\.\d{1,18})?$/', $value) !== 1) {
            return null;
        }

        return (float) $value > 0 ? $value : null;
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private static function sortKeys(array $value, bool $recursive): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        if ($recursive) {
            foreach ($value as $key => $item) {
                if (is_array($item)) {
                    $value[$key] = self::sortKeys($item, true);
                }
            }
        }

        return $value;
    }

    private function methodFor(DepositRequest $deposit): DepositMethod
    {
        $method = $this->depositMethods->find($deposit->deposit_method);

        if ($method === null) {
            throw new GatewayException("Unknown deposit method [{$deposit->deposit_method}].");
        }

        return $method;
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->timeout(max(1, (int) config('deposits.online.timeout_seconds', 15)))
            ->acceptJson()
            ->asJson()
            ->withHeaders(['x-api-key' => $this->apiKey()]);
    }

    private function baseUrl(): string
    {
        $configured = trim((string) config('deposits.gateways.nowpayments.base_url', ''));

        return $configured !== '' ? rtrim($configured, '/').'/' : self::DEFAULT_BASE_URLS[$this->environment()];
    }

    private function environment(): string
    {
        return (string) config('deposits.gateways.nowpayments.environment', 'sandbox');
    }

    private function apiKey(): string
    {
        return trim((string) config('deposits.gateways.nowpayments.api_key', ''));
    }
}
