<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Domain\Wallet\Gateways\NowPaymentsGateway;
use App\Domain\Wallet\Models\DepositRequest;
use App\Domain\Wallet\Services\DepositMethodRegistry;
use App\Domain\Wallet\Services\DepositService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * NOWPayments' payment callback (IPN). The body is checked against the
 * x-nowpayments-sig signature, but even a correctly signed body is never
 * used to credit anything: it only tells Ellipzo which deposit to check
 * early, and the deposit is then checked with NOWPayments' status API,
 * the same check the schedule, the advertiser and staff run. So a forged
 * or replayed callback can at most cause one extra status check.
 */
final class NowPaymentsIpnController extends Controller
{
    public function __invoke(Request $request, DepositService $deposits, DepositMethodRegistry $methods): JsonResponse
    {
        if (NowPaymentsGateway::ipnSecret() === '') {
            abort(404);
        }

        $payload = json_decode($request->getContent(), true);

        if (! is_array($payload) || ! NowPaymentsGateway::signatureIsValid($payload, (string) $request->header('x-nowpayments-sig', ''))) {
            return response()->json(['ok' => false], 401);
        }

        $orderId = $payload['order_id'] ?? null;
        $paymentId = $payload['payment_id'] ?? null;

        $deposit = is_string($orderId) && strlen($orderId) <= 40
            ? DepositRequest::query()->find($orderId)
            : null;

        // Signed but not one of ours (or not for this payment): say thanks
        // so NOWPayments stops retrying, and do nothing.
        if ($deposit === null
            || ! $deposit->isOnline()
            || $deposit->gateway_token === null
            || (string) $paymentId !== $deposit->gateway_token
            || $methods->find($deposit->deposit_method)?->gateway !== NowPaymentsGateway::class
        ) {
            return response()->json(['ok' => true]);
        }

        try {
            $deposits->checkOnline($deposit);
        } catch (Throwable $exception) {
            // The schedule checks it again; NOWPayments may retry too.
            report($exception);

            return response()->json(['ok' => false], 503);
        }

        return response()->json(['ok' => true]);
    }
}
