<?php

declare(strict_types=1);

namespace App\Http\Controllers\Advertise;

use App\Domain\Wallet\Enums\DepositErrorCode;
use App\Domain\Wallet\Enums\DepositStatus;
use App\Domain\Wallet\Exceptions\DepositException;
use App\Domain\Wallet\Models\DepositRequest;
use App\Domain\Wallet\Services\DepositPresenter;
use App\Domain\Wallet\Services\DepositService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Wallet\StartOnlineDepositRequest;
use App\Http\Requests\Wallet\StoreDepositRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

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
        $status = $request->session()->get('status');

        return Inertia::render('advertise/funds/index', [
            ...$this->presenter->presentForUser($request->user()),
            // Set when the advertiser comes back from an online payment.
            'returnStatus' => is_string($status) && str_starts_with($status, 'deposit-') ? $status : null,
        ]);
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

    /**
     * Starts an online payment and sends the advertiser to the gateway.
     * Khalti gives a payment page to open; eSewa needs a form posted from
     * the browser, so the advertiser goes to our own page that posts it;
     * NOWPayments gives a wallet address to send the coin to.
     */
    public function startOnline(StartOnlineDepositRequest $request): SymfonyResponse
    {
        try {
            [$deposit, $start] = $this->deposits->startOnline(
                $request->user(),
                $request->string('method')->toString(),
                $request->string('amount')->toString(),
            );
        } catch (DepositException $exception) {
            return back()->withErrors([self::fieldFor($exception->reason) => $exception->getMessage()])->withInput();
        }

        // NOWPayments gives an address and amount to send; the Funds page
        // shows them on the deposit.
        if ($start->isAddress()) {
            return redirect()->route('advertise.funds.index')->with('status', 'deposit-send-crypto');
        }

        return Inertia::location($start->isForm()
            ? route('advertise.funds.pay', $deposit)
            : $start->url);
    }

    /**
     * Our own page that posts the signed form to eSewa. Not an Inertia
     * page: it must leave the app with a real form POST.
     */
    public function pay(Request $request, DepositRequest $deposit): HttpResponse|RedirectResponse
    {
        abort_unless($deposit->user_id === $request->user()->id, 404);

        $start = $this->deposits->paymentForm($request->user(), $deposit);

        if ($start === null) {
            return redirect()->route('advertise.funds.index')->with('status', 'deposit-payment-closed');
        }

        $label = $this->presenter->methodLabel($deposit);

        return response()
            ->view('deposits.gateway-form', ['start' => $start, 'label' => $label])
            ->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    /**
     * Lets the advertiser ask again about their own online payment.
     */
    public function check(Request $request, DepositRequest $deposit): RedirectResponse
    {
        abort_unless($deposit->user_id === $request->user()->id && $deposit->isOnline(), 404);

        $checked = $this->deposits->checkOnline($deposit);

        return redirect()->route('advertise.funds.index')->with('status', self::statusAfterCheck($checked));
    }

    public static function statusAfterCheck(DepositRequest $deposit): string
    {
        return match ($deposit->status) {
            DepositStatus::Approved => 'deposit-paid',
            DepositStatus::Failed => 'deposit-failed',
            DepositStatus::Pending, DepositStatus::Processing => 'deposit-in-review',
            default => 'deposit-waiting',
        };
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
            DepositErrorCode::UnknownMethod,
            DepositErrorCode::MethodNotInCountry => 'method',
            DepositErrorCode::InvalidAmount,
            DepositErrorCode::WholeRupeesOnly,
            DepositErrorCode::BelowMinimum,
            DepositErrorCode::AboveMaximum => 'amount',
            DepositErrorCode::InvalidReference,
            DepositErrorCode::InvalidTransactionHash,
            DepositErrorCode::DuplicateReference => 'reference',
            DepositErrorCode::InvalidProof => 'proof',
            default => 'deposit',
        };
    }
}
