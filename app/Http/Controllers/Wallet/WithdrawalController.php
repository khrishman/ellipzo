<?php

declare(strict_types=1);

namespace App\Http\Controllers\Wallet;

use App\Domain\Risk\Enums\RiskEvent;
use App\Domain\Risk\Services\RiskSignalRecorder;
use App\Domain\Wallet\Enums\WithdrawalErrorCode;
use App\Domain\Wallet\Exceptions\WithdrawalException;
use App\Domain\Wallet\Models\WithdrawalRequest;
use App\Domain\Wallet\Services\WithdrawalPresenter;
use App\Domain\Wallet\Services\WithdrawalService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Wallet\StoreWithdrawalRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The signed-in user's own withdrawals. Only ever acts on
 * $request->user(); a withdrawal id in the URL that belongs to someone
 * else is answered with 404, never 403, so ids can't be probed.
 */
final class WithdrawalController extends Controller
{
    public function __construct(
        private readonly WithdrawalService $withdrawals,
        private readonly WithdrawalPresenter $presenter,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('wallet/withdrawals/index', $this->presenter->presentForUser($request->user()));
    }

    public function store(StoreWithdrawalRequest $request): RedirectResponse
    {
        try {
            $this->withdrawals->request(
                $request->user(),
                $request->string('method')->toString(),
                $request->string('destination')->toString(),
                $request->string('amount')->toString(),
            );
        } catch (WithdrawalException $exception) {
            return back()->withErrors([self::fieldFor($exception->reason) => $exception->getMessage()])->withInput();
        }

        // After the request exists, so a flag raised now also pauses it.
        app(RiskSignalRecorder::class)->record($request->user(), RiskEvent::WithdrawalRequested, $request);

        return redirect()->route('withdrawals.index')->with('status', 'withdrawal-requested');
    }

    public function cancel(Request $request, WithdrawalRequest $withdrawal): RedirectResponse
    {
        abort_unless($withdrawal->user_id === $request->user()->id, 404);

        try {
            $this->withdrawals->cancel($request->user(), $withdrawal);
        } catch (WithdrawalException $exception) {
            return back()->withErrors(['withdrawal' => $exception->getMessage()]);
        }

        return redirect()->route('withdrawals.index')->with('status', 'withdrawal-cancelled');
    }

    private static function fieldFor(WithdrawalErrorCode $reason): string
    {
        return match ($reason) {
            WithdrawalErrorCode::UnknownMethod,
            WithdrawalErrorCode::MethodNotInCountry => 'method',
            WithdrawalErrorCode::InvalidDestination,
            WithdrawalErrorCode::OwnDepositAddress => 'destination',
            WithdrawalErrorCode::InvalidAmount,
            WithdrawalErrorCode::BelowMinimum,
            WithdrawalErrorCode::AboveMaximum,
            WithdrawalErrorCode::DailyLimitReached,
            WithdrawalErrorCode::MonthlyLimitReached,
            WithdrawalErrorCode::InsufficientBalance => 'amount',
            default => 'withdrawal',
        };
    }
}
