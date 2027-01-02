<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Domain\Wallet\Enums\WithdrawalStatus;
use App\Domain\Wallet\Gateways\NowPaymentsPayoutProvider;
use App\Domain\Wallet\Models\WithdrawalRequest;
use App\Domain\Wallet\Services\ProviderPayoutService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * NOWPayments' payout callback. Checked against the x-nowpayments-sig
 * signature, but never trusted: it only says which batch to ask
 * NOWPayments about early, the same check payouts:check-provider runs.
 */
final class NowPaymentsPayoutIpnController extends Controller
{
    public function __invoke(Request $request, ProviderPayoutService $payouts): JsonResponse
    {
        if (NowPaymentsPayoutProvider::ipnSecret() === '') {
            abort(404);
        }

        $payload = json_decode($request->getContent(), true);

        if (! is_array($payload) || ! NowPaymentsPayoutProvider::signatureIsValid($payload, (string) $request->header('x-nowpayments-sig', ''))) {
            return response()->json(['ok' => false], 401);
        }

        $payoutId = $payload['id'] ?? null;

        $withdrawal = (is_string($payoutId) || is_int($payoutId)) && strlen((string) $payoutId) <= 100
            ? WithdrawalRequest::query()
                ->where('provider', 'nowpayments')
                ->where('provider_payout_id', (string) $payoutId)
                ->where('status', WithdrawalStatus::Processing->value)
                ->first()
            : null;

        if ($withdrawal === null || $withdrawal->provider_batch_id === null) {
            return response()->json(['ok' => true]);
        }

        try {
            if (! $payouts->sync($withdrawal->provider_batch_id)) {
                return response()->json(['ok' => false], 503);
            }
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['ok' => false], 503);
        }

        return response()->json(['ok' => true]);
    }
}
