<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Domain\Wallet\Gateways\StripeCheckoutGateway;
use App\Domain\Wallet\Models\DepositRequest;
use App\Domain\Wallet\Services\DepositMethodRegistry;
use App\Domain\Wallet\Services\DepositReturnService;
use App\Domain\Wallet\Services\DepositService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Stripe's webhook for card deposits. The raw body is checked against the
 * Stripe-Signature header, but even a correctly signed event is never used
 * to move money: it only says which deposit to ask Stripe about early.
 *
 *   checkout.session.*  -> DepositService::checkOnline (is it paid?)
 *   charge.refunded, charge.refund.updated, refund.*, charge.dispute.*
 *                       -> DepositReturnService::sync (refunds, chargebacks)
 *
 * Both then ask Stripe's API directly, the same checks the schedule runs.
 * So a forged or replayed event can at most cause one extra check.
 */
final class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, DepositService $deposits, DepositReturnService $returns, DepositMethodRegistry $methods): JsonResponse
    {
        if (StripeCheckoutGateway::webhookSecret() === '') {
            abort(404);
        }

        $payload = $request->getContent();

        if (! StripeCheckoutGateway::signatureIsValid($payload, (string) $request->header('Stripe-Signature', ''))) {
            return response()->json(['ok' => false], 400);
        }

        $event = json_decode($payload, true);
        $type = is_array($event) && is_string($event['type'] ?? null) ? $event['type'] : '';
        $object = is_array($event) && is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];

        try {
            if (str_starts_with($type, 'checkout.session.')) {
                $deposit = $this->stripeDeposit($methods, $object['client_reference_id'] ?? null);

                if ($deposit !== null && $deposit->gateway_token !== null && $deposit->gateway_token === ($object['id'] ?? null)) {
                    $deposits->checkOnline($deposit);
                }
            } elseif (str_starts_with($type, 'charge.refund') || str_starts_with($type, 'refund.') || str_starts_with($type, 'charge.dispute.')) {
                $paymentIntent = $object['payment_intent'] ?? null;
                $paymentIntent = is_array($paymentIntent) ? ($paymentIntent['id'] ?? null) : $paymentIntent;

                if (is_string($paymentIntent) && str_starts_with($paymentIntent, 'pi_') && strlen($paymentIntent) <= 100) {
                    $deposit = DepositRequest::query()->where('gateway_transaction_id', $paymentIntent)->first();

                    if ($deposit !== null && $this->usesStripe($methods, $deposit) && ! $returns->sync($deposit)) {
                        // Stripe couldn't be asked just now: let it retry.
                        return response()->json(['ok' => false], 503);
                    }
                }
            }
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['ok' => false], 503);
        }

        // Signed but not ours, or not an event Ellipzo uses: say thanks so
        // Stripe stops retrying.
        return response()->json(['ok' => true]);
    }

    private function stripeDeposit(DepositMethodRegistry $methods, mixed $id): ?DepositRequest
    {
        if (! is_string($id) || strlen($id) > 40) {
            return null;
        }

        $deposit = DepositRequest::query()->find($id);

        return $deposit !== null && $deposit->isOnline() && $this->usesStripe($methods, $deposit) ? $deposit : null;
    }

    private function usesStripe(DepositMethodRegistry $methods, DepositRequest $deposit): bool
    {
        return $methods->find($deposit->deposit_method)?->gateway === StripeCheckoutGateway::class;
    }
}
