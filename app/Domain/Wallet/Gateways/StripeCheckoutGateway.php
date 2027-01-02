<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Gateways;

use App\Domain\Wallet\Contracts\RefundableDepositGateway;
use App\Domain\Wallet\Data\DepositGatewayResult;
use App\Domain\Wallet\Data\GatewayReturn;
use App\Domain\Wallet\Data\GatewayStart;
use App\Domain\Wallet\Enums\DepositReturnKind;
use App\Domain\Wallet\Enums\GatewayOutcome;
use App\Domain\Wallet\Exceptions\GatewayException;
use App\Domain\Wallet\Models\DepositRequest;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * Card deposits through Stripe Checkout (api.stripe.com/v1), the hosted
 * payment page. Stripe shows cards, and Apple Pay and Google Pay where the
 * advertiser's device supports them, once those are switched on in the
 * Stripe dashboard. No card number ever reaches Ellipzo.
 *
 * start(): creates a Checkout Session in payment mode for the deposit's
 * USD amount, with the deposit id as client_reference_id and an
 * Idempotency-Key, so a retried start can't open two payments. The
 * advertiser is sent to the session's url.
 *
 * check(): retrieves the session with the secret key. Only a complete
 * session with payment_status "paid", in USD, for this deposit, counts as
 * paid; the reference stored against double credits is its PaymentIntent
 * id. An expired session closes the deposit.
 *
 * returns(): lists the refunds and disputes on that PaymentIntent.
 * A refund counts once it has succeeded. A dispute counts once money was
 * taken (needs_response, under_review, lost), and as money back when it
 * was won; enquiries (warning_*) and prevented disputes take nothing.
 *
 * The signed webhook only asks for an early check() or returns() - its
 * body is never trusted.
 *
 * Stripe keys start sk_test_ (test mode, never used on a production
 * server) or sk_live_. Restricted keys (rk_) work too if they can write
 * Checkout Sessions and read refunds and disputes.
 */
final class StripeCheckoutGateway implements RefundableDepositGateway
{
    private const string DEFAULT_BASE_URL = 'https://api.stripe.com/v1/';

    /** Stripe keeps a Checkout Session open for 30 minutes to 24 hours. */
    private const int MIN_SESSION_MINUTES = 31;

    private const int MAX_SESSION_MINUTES = 23 * 60;

    public function isReady(): bool
    {
        $mode = self::keyMode($this->secretKey());

        if ($mode === null) {
            return false;
        }

        return ! ($mode === 'test' && GatewaySupport::testModeForbidden());
    }

    public function start(DepositRequest $deposit, string $successUrl, string $failureUrl): GatewayStart
    {
        if ($deposit->currency !== 'USD') {
            throw new GatewayException('Card deposits are taken in USD.');
        }

        $minutes = $deposit->payment_expires_at !== null
            ? (int) ceil(Carbon::now()->diffInMinutes($deposit->payment_expires_at, false))
            : 60;
        $expiresAt = Carbon::now()->addMinutes(min(self::MAX_SESSION_MINUTES, max(self::MIN_SESSION_MINUTES, $minutes)));

        $payload = [
            'mode' => 'payment',
            'client_reference_id' => $deposit->id,
            'success_url' => $successUrl,
            'cancel_url' => $failureUrl,
            'expires_at' => $expiresAt->getTimestamp(),
            'submit_type' => 'pay',
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => 'usd',
                    'unit_amount' => $deposit->amount_minor,
                    'product_data' => ['name' => 'Ellipzo advertising balance'],
                ],
            ]],
            'metadata' => ['deposit_id' => $deposit->id],
            'payment_intent_data' => ['metadata' => ['deposit_id' => $deposit->id]],
        ];

        $descriptor = trim((string) config('deposits.gateways.stripe.statement_descriptor_suffix', ''));

        if ($descriptor !== '') {
            $payload['payment_intent_data']['statement_descriptor_suffix'] = substr($descriptor, 0, 22);
        }

        try {
            $response = $this->client()
                ->withHeaders(['Idempotency-Key' => 'ellipzo-deposit-'.$deposit->id])
                ->post('checkout/sessions', $payload);
        } catch (Throwable $exception) {
            throw new GatewayException('Stripe create Checkout Session request failed.', previous: $exception);
        }

        $body = $response->json();

        if (! $response->successful() || ! is_array($body)) {
            throw new GatewayException('Stripe refused to start the payment (HTTP '.$response->status().').');
        }

        $sessionId = GatewaySupport::reference($body['id'] ?? null);
        $url = is_string($body['url'] ?? null) ? $body['url'] : null;

        if ($sessionId === null
            || ! str_starts_with($sessionId, 'cs_')
            || $url === null
            || (string) ($body['client_reference_id'] ?? '') !== $deposit->id
        ) {
            throw new GatewayException('Stripe gave an unusable Checkout Session.');
        }

        try {
            return new GatewayStart(url: $url, token: $sessionId, expiresAt: $expiresAt);
        } catch (InvalidArgumentException $exception) {
            throw new GatewayException('Stripe gave an unusable Checkout Session.', previous: $exception);
        }
    }

    public function check(DepositRequest $deposit): DepositGatewayResult
    {
        if ($deposit->gateway_token === null) {
            return DepositGatewayResult::unknown();
        }

        try {
            $response = $this->client()->get('checkout/sessions/'.rawurlencode($deposit->gateway_token));
        } catch (Throwable $exception) {
            report($exception);

            return DepositGatewayResult::unknown();
        }

        $body = $response->json();

        if (! $response->successful() || ! is_array($body)) {
            return DepositGatewayResult::unknown();
        }

        $status = GatewaySupport::status($body['status'] ?? null);
        $paymentStatus = GatewaySupport::status($body['payment_status'] ?? null);

        if ($status === null || $paymentStatus === null) {
            return DepositGatewayResult::unknown();
        }

        $shown = $status === 'complete' ? $paymentStatus : $status;

        // The answer must be about this session and this deposit.
        if ((string) ($body['id'] ?? '') !== $deposit->gateway_token
            || (string) ($body['client_reference_id'] ?? '') !== $deposit->id
        ) {
            return DepositGatewayResult::unknown($shown);
        }

        return match (true) {
            $status === 'open' => new DepositGatewayResult(GatewayOutcome::Waiting, $shown),
            $status === 'expired' => new DepositGatewayResult(GatewayOutcome::Failed, $shown),
            $status === 'complete' && $paymentStatus === 'paid' => $this->paid($body, $shown),
            // A delayed payment method (bank debit) still settling.
            $status === 'complete' && $paymentStatus === 'unpaid' => new DepositGatewayResult(GatewayOutcome::Waiting, $shown),
            $status === 'complete' => new DepositGatewayResult(GatewayOutcome::NeedsReview, $shown),
            default => DepositGatewayResult::unknown($shown),
        };
    }

    public function returns(DepositRequest $deposit): ?array
    {
        $paymentIntent = $deposit->gateway_transaction_id;

        if ($paymentIntent === null || ! str_starts_with($paymentIntent, 'pi_')) {
            return null;
        }

        $refunds = $this->listFor('refunds', $paymentIntent);
        $disputes = $this->listFor('disputes', $paymentIntent);

        if ($refunds === null || $disputes === null) {
            return null;
        }

        $returns = [];

        foreach ($refunds as $refund) {
            $return = $this->returnFrom($refund, DepositReturnKind::Refund, $paymentIntent);

            if ($return !== null) {
                $returns[] = $return;
            }
        }

        foreach ($disputes as $dispute) {
            $return = $this->returnFrom($dispute, DepositReturnKind::Chargeback, $paymentIntent);

            if ($return !== null) {
                $returns[] = $return;
            }
        }

        return $returns;
    }

    /**
     * Whether a webhook body was signed with Ellipzo's endpoint secret:
     * the Stripe-Signature header's v1 value is HMAC-SHA256 of
     * "{t}.{raw body}", and t must be within the tolerance (5 minutes) so
     * an old signed body can't be replayed later.
     */
    public static function signatureIsValid(string $payload, string $header, ?int $now = null): bool
    {
        $secret = self::webhookSecret();

        if ($secret === '' || $header === '' || strlen($header) > 2000) {
            return false;
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && preg_match('/^[0-9a-f]{64}$/', $value) === 1) {
                $signatures[] = $value;
            }
        }

        $tolerance = max(1, (int) config('deposits.gateways.stripe.webhook_tolerance_seconds', 300));

        if ($timestamp === null || $signatures === [] || abs(($now ?? time()) - $timestamp) > $tolerance) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    public static function webhookSecret(): string
    {
        return trim((string) config('deposits.gateways.stripe.webhook_secret', ''));
    }

    /**
     * test or live from the key's prefix, or null for no key or one that
     * isn't a Stripe secret key.
     */
    public static function keyMode(string $key): ?string
    {
        return match (true) {
            preg_match('/^(sk|rk)_test_[A-Za-z0-9]{10,}$/', $key) === 1 => 'test',
            preg_match('/^(sk|rk)_live_[A-Za-z0-9]{10,}$/', $key) === 1 => 'live',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function paid(array $body, string $shown): DepositGatewayResult
    {
        $currency = is_string($body['currency'] ?? null) ? strtolower($body['currency']) : null;
        $amount = $body['amount_total'] ?? null;
        $paymentIntent = $body['payment_intent'] ?? null;

        // payment_intent can come back expanded as an object.
        if (is_array($paymentIntent)) {
            $paymentIntent = $paymentIntent['id'] ?? null;
        }

        $reference = GatewaySupport::reference($paymentIntent);

        if ($currency !== 'usd' || ! is_int($amount) || $amount <= 0 || $reference === null || ! str_starts_with($reference, 'pi_')) {
            return new DepositGatewayResult(GatewayOutcome::NeedsReview, $shown);
        }

        return new DepositGatewayResult(GatewayOutcome::Paid, $shown, $reference, $amount);
    }

    /**
     * Every refund or dispute on a PaymentIntent, or null when Stripe
     * couldn't be asked. Stops after 10 pages of 100, far more than one
     * deposit can have.
     *
     * @return list<array<string, mixed>>|null
     */
    private function listFor(string $resource, string $paymentIntent): ?array
    {
        $items = [];
        $startingAfter = null;

        for ($page = 0; $page < 10; $page++) {
            $query = ['payment_intent' => $paymentIntent, 'limit' => 100];

            if ($startingAfter !== null) {
                $query['starting_after'] = $startingAfter;
            }

            try {
                $response = $this->client()->get($resource, $query);
            } catch (Throwable $exception) {
                report($exception);

                return null;
            }

            $body = $response->json();

            if (! $response->successful() || ! is_array($body) || ! is_array($body['data'] ?? null)) {
                return null;
            }

            foreach ($body['data'] as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }

            $last = end($body['data']);

            if (($body['has_more'] ?? false) !== true || ! is_array($last) || ! is_string($last['id'] ?? null)) {
                return $items;
            }

            $startingAfter = $last['id'];
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function returnFrom(array $item, DepositReturnKind $kind, string $paymentIntent): ?GatewayReturn
    {
        $id = GatewaySupport::reference($item['id'] ?? null);
        $status = GatewaySupport::status($item['status'] ?? null);
        $amount = $item['amount'] ?? null;
        $currency = is_string($item['currency'] ?? null) ? strtolower($item['currency']) : null;
        $itemIntent = $item['payment_intent'] ?? null;

        if (is_array($itemIntent)) {
            $itemIntent = $itemIntent['id'] ?? null;
        }

        if ($id === null || $status === null || ! is_int($amount) || $amount <= 0 || $currency !== 'usd' || $itemIntent !== $paymentIntent) {
            return null;
        }

        if ($kind === DepositReturnKind::Refund) {
            return $status === 'succeeded' ? new GatewayReturn($kind, $id, $amount, providerStatus: $status) : null;
        }

        return match ($status) {
            'needs_response', 'under_review', 'lost' => new GatewayReturn($kind, $id, $amount, providerStatus: $status),
            'won' => new GatewayReturn($kind, $id, $amount, moneyBack: true, providerStatus: $status),
            // warning_* are enquiries (no money moved); prevented took nothing.
            default => null,
        };
    }

    private function client(): PendingRequest
    {
        $client = Http::baseUrl($this->baseUrl())
            ->timeout(max(1, (int) config('deposits.online.timeout_seconds', 15)))
            ->acceptJson()
            ->asForm()
            ->withToken($this->secretKey());

        // Stripe uses the account's default API version unless one is
        // pinned here. The fields read above are the same in every
        // version since 2022.
        $version = trim((string) config('deposits.gateways.stripe.api_version', ''));

        return $version !== '' ? $client->withHeaders(['Stripe-Version' => $version]) : $client;
    }

    private function baseUrl(): string
    {
        $configured = trim((string) config('deposits.gateways.stripe.base_url', ''));

        return $configured !== '' ? rtrim($configured, '/').'/' : self::DEFAULT_BASE_URL;
    }

    private function secretKey(): string
    {
        return trim((string) config('deposits.gateways.stripe.secret_key', ''));
    }
}
