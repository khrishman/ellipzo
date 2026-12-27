<?php

declare(strict_types=1);

namespace App\Http\Controllers\Advertise;

use App\Domain\Wallet\Enums\DepositErrorCode;
use App\Domain\Wallet\Exceptions\DepositException;
use App\Domain\Wallet\Models\DepositRequest;
use App\Domain\Wallet\Services\DepositPresenter;
use App\Domain\Wallet\Services\DepositService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Wallet\StoreDepositRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The signed-in advertiser's own deposits (the Funds page). Only ever
 * acts on $request->user(); a deposit id in the URL that belongs to
 * someone else is answered with 404, never 403, so ids can't be probed.
 */
final class DepositController extends Controller
{
    public function __construct(
        private readonly DepositService $deposits,
        private readonly DepositPresenter $presenter,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('advertise/funds/index', $this->presenter->presentForUser($request->user()));
    }

    public function store(StoreDepositRequest $request): RedirectResponse
    {
        try {
            $this->deposits->request(
                $request->user(),
                $request->string('method')->toString(),
                $request->string('amount')->toString(),
                $request->string('reference')->toString(),
                $request->file('proof'),
            );
        } catch (DepositException $exception) {
            return back()->withErrors([self::fieldFor($exception->reason) => $exception->getMessage()])->withInput();
        }

        return redirect()->route('advertise.funds.index')->with('status', 'deposit-requested');
    }

    public function cancel(Request $request, DepositRequest $deposit): RedirectResponse
    {
        abort_unless($deposit->user_id === $request->user()->id, 404);

        try {
            $this->deposits->cancel($request->user(), $deposit);
        } catch (DepositException $exception) {
            return back()->withErrors(['deposit' => $exception->getMessage()]);
        }

        return redirect()->route('advertise.funds.index')->with('status', 'deposit-cancelled');
    }

    private static function fieldFor(DepositErrorCode $reason): string
    {
        return match ($reason) {
            DepositErrorCode::UnknownMethod => 'method',
            DepositErrorCode::InvalidAmount,
            DepositErrorCode::BelowMinimum,
            DepositErrorCode::AboveMaximum => 'amount',
            DepositErrorCode::InvalidReference,
            DepositErrorCode::DuplicateReference => 'reference',
            DepositErrorCode::InvalidProof => 'proof',
            default => 'deposit',
        };
    }
}
