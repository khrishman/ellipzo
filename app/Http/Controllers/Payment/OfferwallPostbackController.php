<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Domain\Offerwall\Services\OfferwallService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * An offerwall's postback: a worker completed (or the provider reversed)
 * an offer. Only a postback signed with the provider's secret is used,
 * and each provider conversion is credited at most once.
 */
final class OfferwallPostbackController extends Controller
{
    public function __invoke(Request $request, OfferwallService $offerwalls, string $provider): Response
    {
        $offerwall = $offerwalls->provider($provider);

        if ($offerwall === null || ! $offerwall->isReady()) {
            abort(404);
        }

        $postback = $offerwall->parsePostback($request);

        if ($postback === null) {
            return response('0', 403)->header('Content-Type', 'text/plain');
        }

        try {
            $offerwalls->handle($offerwall, $postback);
        } catch (Throwable $exception) {
            report($exception);

            return response('0', 503)->header('Content-Type', 'text/plain');
        }

        return response($offerwall->acceptedResponse(), 200)->header('Content-Type', 'text/plain');
    }
}
