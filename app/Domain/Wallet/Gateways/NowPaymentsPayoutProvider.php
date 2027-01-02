<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Gateways;

use App\Domain\Wallet\Contracts\PayoutProvider;
use App\Domain\Wallet\Data\ProviderPayoutItem;
use App\Domain\Wallet\Data\ProviderPayoutLine;
use App\Domain\Wallet\Data\ProviderPayoutResult;
use App\Domain\Wallet\Exceptions\GatewayException;
use App\Domain\Wallet\Exceptions\ProviderPayoutUncertainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Crypto payouts through NOWPayments' payout API (api.nowpayments.io/v1).
 *
 * send(): POST auth with the dashboard email and password for a JWT
 * (valid 5 minutes), then POST payout with the JWT and the API key: one
 * withdrawal per request, each with its withdrawal id as
 * unique_external_id. NOWPayments answers with a batch id and one payout
 * id per withdrawal, all waiting for confirmation.
 *
 * verify(): POST payout/{batch}/verify with the 2FA code a staff member
 * typed. Nothing leaves Ellipzo's NOWPayments balance before this.
 *
 * status(): GET payout/{batch}. finished (with a hash) and rejected are
 * final; failed needs staff to check with NOWPayments first.
 *
 * Calls only come from IP addresses whitelisted in the NOWPayments
 * dashboard, so a stolen key alone can't send payouts.
 */
final class NowPaymentsPayoutProvider implements PayoutProvider
{
    private const array DEFAULT_BASE_URLS = [
        'sandbox' => 'https://api-sandbox.nowpayments.io/v1/',
        'live' => 'https://api.nowpayments.io/v1/',
    ];

    public function isReady(): bool
    {
        $environment = $this->environment();

        if (! (bool) $this->config('enabled', false)
            || ! isset(self::DEFAULT_BASE_URLS[$environment])
            || $this->apiKey() === ''
            || trim((string) $this->config('email', '')) === ''
            || (string) $this->config('password', '') === ''
        ) {
            return false;
        }

        return ! ($environment === 'sandbox' && GatewaySupport::testModeForbidden());
    }

    public function send(array $lines): ProviderPayoutResult
    {
        $token = $this->token();

        $withdrawals = [];

        foreach ($lines as $line) {
            $item = [
                'address' => $line->address,
                'currency' => $line->currency,
                'amount' => (float) $line->amount,
                'unique_external_id' => $line->withdrawalId,
            ];

            if (self::ipnSecret() !== '') {
                $item['ipn_callback_url'] = route('payments.nowpayments.payout-ipn');
            }

            $withdrawals[] = $item;
        }

        $payload = ['withdrawals' => $withdrawals];

        if (self::ipnSecret() !== '') {
            $payload['ipn_callback_url'] = route('payments.nowpayments.payout-ipn');
        }

        try {
            $response = $this->client()->withToken($token)->post('payout', $payload);
        } catch (ConnectionException $exception) {
            throw new ProviderPayoutUncertainException('NOWPayments did not answer the payout request.', previous: $exception);
        } catch (Throwable $exception) {
            throw new GatewayException('NOWPayments payout request failed before sending.', previous: $exception);
        }

        if ($response->serverError()) {
            throw new ProviderPayoutUncertainException('NOWPayments answered the payout request with HTTP '.$response->status().'.');
        }

        $body = $response->json();

        if (! $response->successful() || ! is_array($body)) {
            throw new GatewayException('NOWPayments refused the payout batch (HTTP '.$response->status().').');
        }

        $result = $this->result($body);

        if ($result === null || count($result->items) !== count($lines)) {
            // It answered, so a batch may exist: treat it as unclear.
            throw new ProviderPayoutUncertainException('NOWPayments gave an unusable payout batch.');
        }

        return $result;
    }

    public function verify(string $batchId, string $code): bool
    {
        $token = $this->token();

        try {
            $response = $this->client()->withToken($token)->post('payout/'.rawurlencode($batchId).'/verify', [
                'verification_code' => $code,
            ]);
        } catch (Throwable $exception) {
            throw new GatewayException('NOWPayments verify request failed.', previous: $exception);
        }

        if ($response->successful()) {
            return true;
        }

        if ($response->status() === 400 || $response->status() === 401 || $response->status() === 403) {
            return false;
        }

        throw new GatewayException('NOWPayments could not verify the batch (HTTP '.$response->status().').');
    }

    public function status(string $batchId): ?ProviderPayoutResult
    {
        try {
            $response = $this->client()->get('payout/'.rawurlencode($batchId));
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        $body = $response->json();

        if (! $response->successful() || ! is_array($body)) {
            return null;
        }

        $result = $this->result($body);

        return $result !== null && $result->batchId === $batchId ? $result : null;
    }

    public function balances(): ?array
    {
        try {
            $response = $this->client()->get('balance');
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        $body = $response->json();

        if (! $response->successful() || ! is_array($body)) {
            return null;
        }

        $balances = [];

        foreach ($body as $coin => $entry) {
            if (is_string($coin) && preg_match('/^[a-z0-9]{2,20}$/', $coin) === 1 && is_array($entry)) {
                $amount = self::decimal($entry['amount'] ?? null);

                if ($amount !== null) {
                    $balances[$coin] = $amount;
                }
            }
        }

        return $balances;
    }

    /**
     * Whether a payout callback was signed with the IPN secret. Same
     * scheme as NOWPayments' payment callbacks.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function signatureIsValid(array $payload, string $signature): bool
    {
        return NowPaymentsGateway::signatureIsValid($payload, $signature);
    }

    public static function ipnSecret(): string
    {
        return trim((string) config('payouts.providers.nowpayments.ipn_secret', ''));
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function result(array $body): ?ProviderPayoutResult
    {
        $batchId = GatewaySupport::reference($body['id'] ?? null);
        $withdrawals = $body['withdrawals'] ?? null;

        if ($batchId === null || ! is_array($withdrawals)) {
            return null;
        }

        $items = [];

        foreach ($withdrawals as $withdrawal) {
            if (! is_array($withdrawal)) {
                return null;
            }

            $payoutId = GatewaySupport::reference($withdrawal['id'] ?? null);
            $status = GatewaySupport::status($withdrawal['status'] ?? null);
            $itemBatch = $withdrawal['batch_withdrawal_id'] ?? $batchId;

            if ($payoutId === null || $status === null || (string) $itemBatch !== $batchId) {
                return null;
            }

            $error = $withdrawal['error'] ?? null;

            $items[] = new ProviderPayoutItem(
                payoutId: $payoutId,
                externalId: is_string($withdrawal['unique_external_id'] ?? null) ? $withdrawal['unique_external_id'] : null,
                status: strtolower($status),
                address: is_string($withdrawal['address'] ?? null) ? $withdrawal['address'] : null,
                currency: is_string($withdrawal['currency'] ?? null) ? strtolower($withdrawal['currency']) : null,
                amount: self::decimal($withdrawal['amount'] ?? null),
                hash: is_string($withdrawal['hash'] ?? null) && $withdrawal['hash'] !== '' ? $withdrawal['hash'] : null,
                error: is_string($error) && $error !== '' ? substr((string) preg_replace('/[^\pL\pN .,:;()\'"_-]/u', '', $error), 0, 200) : null,
            );
        }

        return new ProviderPayoutResult($batchId, $items);
    }

    private function token(): string
    {
        try {
            $response = $this->client()->post('auth', [
                'email' => (string) $this->config('email', ''),
                'password' => (string) $this->config('password', ''),
            ]);
        } catch (Throwable $exception) {
            throw new GatewayException('NOWPayments sign-in request failed.', previous: $exception);
        }

        $token = $response->json('token');

        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new GatewayException('NOWPayments refused the payout sign-in (HTTP '.$response->status().').');
        }

        return $token;
    }

    private static function decimal(mixed $value): ?string
    {
        if (is_int($value)) {
            return $value >= 0 ? (string) $value : null;
        }

        if (is_float($value)) {
            $value = rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
        }

        return is_string($value) && preg_match('/^\d{1,12}(?:\.\d{1,18})?$/', $value) === 1 ? $value : null;
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->timeout(max(1, (int) $this->config('timeout_seconds', 20)))
            ->acceptJson()
            ->asJson()
            ->withHeaders(['x-api-key' => $this->apiKey()]);
    }

    private function baseUrl(): string
    {
        $configured = trim((string) $this->config('base_url', ''));

        return $configured !== '' ? rtrim($configured, '/').'/' : self::DEFAULT_BASE_URLS[$this->environment()];
    }

    private function environment(): string
    {
        return (string) $this->config('environment', 'sandbox');
    }

    private function apiKey(): string
    {
        return trim((string) $this->config('api_key', ''));
    }

    private function config(string $key, mixed $default = null): mixed
    {
        return config('payouts.providers.nowpayments.'.$key, $default);
    }
}
