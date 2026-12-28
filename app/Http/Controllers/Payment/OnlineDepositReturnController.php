<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payment;

use App\Domain\Wallet\Models\DepositRequest;
use App\Domain\Wallet\Services\DepositService;
use App\Http\Controllers\Advertise\DepositController;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;

/**
 * Where eSewa and Khalti send the advertiser back after paying. Nothing
 * the gateway adds to this URL is trusted or even read: the visit only
 * triggers a server-to-server check of the deposit with its gateway, the
 * same check the schedule and staff run. So the route needs no sign-in
 * (the session may have lapsed while paying) and tells the visitor
 * nothing about the deposit beyond a generic status on the Funds page,
 * which itself needs the owner's sign-in.
 */
final class OnlineDepositReturnController extends Controller
{
    public function __invoke(DepositService $deposits, DepositRequest $deposit, string $outcome): RedirectResponse
    {
        if (! $deposit->isOnline()) {
            return redirect()->route('advertise.funds.index');
        }

        $checked = $deposits->checkOnline($deposit);

        return redirect()->route('advertise.funds.index')->with('status', DepositController::statusAfterCheck($checked));
    }
}
