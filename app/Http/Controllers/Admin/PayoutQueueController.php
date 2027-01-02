<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Wallet\Enums\WithdrawalStatus;
use App\Domain\Wallet\Exceptions\WithdrawalException;
use App\Domain\Wallet\Models\WithdrawalRequest;
use App\Domain\Wallet\Services\ProviderPayoutService;
use App\Domain\Wallet\Services\WithdrawalPresenter;
use App\Domain\Wallet\Services\WithdrawalService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ClearWithdrawalReviewRequest;
use App\Http\Requests\Admin\MarkWithdrawalPaidRequest;
use App\Http\Requests\Admin\RejectWithdrawalRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The staff payout queue. Viewing needs withdrawals.review; claiming,
 * marking paid and rejecting need withdrawals.approve (routes/admin.php),
 * and WithdrawalService re-checks that permission itself.
 */
final class PayoutQueueController extends Controller
{
    private const array FILTERS = ['open', 'paid', 'rejected', 'cancelled', 'all'];

    public function __construct(
        private readonly WithdrawalService $withdrawals,
        private readonly WithdrawalPresenter $presenter,
        private readonly ProviderPayoutService $providerPayouts,
    ) {}

    public function index(Request $request): Response
    {
        $status = $request->query('status');
        $status = is_string($status) && in_array($status, self::FILTERS, true) ? $status : 'open';

        $query = WithdrawalRequest::query()->with(['user:id,name,email', 'claimer:id,name', 'processor:id,name', 'reviewClearer:id,name']);

        $query = match ($status) {
            'open' => $query->whereIn('status', [WithdrawalStatus::Pending->value, WithdrawalStatus::Processing->value])
                ->orderBy('created_at')->orderBy('id'),
            'all' => $query->orderByDesc('created_at')->orderByDesc('id'),
            default => $query->where('status', $status)->orderByDesc('created_at')->orderByDesc('id'),
        };

        return Inertia::render('admin/payouts/index', [
            'withdrawals' => $this->presenter->presentQueue($query->limit(100)->get(), $request->user()),
            'filter' => $status,
            'filters' => self::FILTERS,
            'canProcess' => $request->user()->can(WithdrawalService::PERMISSION_PROCESS),
            'providerBalances' => $request->user()->can(WithdrawalService::PERMISSION_PROCESS) && $status === 'open'
                ? $this->providerPayouts->balances()
                : [],
        ]);
    }

    /**
     * Sends the chosen waiting requests to the payout provider as one
     * batch. Nothing is paid until the batch is confirmed with its code.
     */
    public function sendToProvider(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'withdrawals' => ['required', 'array', 'min:1', 'max:100'],
            'withdrawals.*' => ['string', 'max:40'],
        ]);

        try {
            $batch = $this->providerPayouts->send($request->user(), array_values($validated['withdrawals']));
        } catch (WithdrawalException $exception) {
            return back()->withErrors(['withdrawal' => $exception->getMessage()]);
        }

        return back()->with('status', $batch === null ? 'provider-unconfirmed' : 'provider-batch-created');
    }

    public function confirmProviderBatch(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'batch' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:20'],
        ]);

        return $this->attempt(fn () => $this->providerPayouts->verify($request->user(), $validated['batch'], $validated['code']), 'provider-batch-confirmed');
    }

    public function checkProvider(WithdrawalRequest $withdrawal): RedirectResponse
    {
        abort_if($withdrawal->provider_batch_id === null, 404);

        if (! $this->providerPayouts->sync($withdrawal->provider_batch_id)) {
            return back()->withErrors(['withdrawal' => 'The payout provider could not be reached just now. Try again in a few minutes.']);
        }

        return back()->with('status', 'provider-checked');
    }

    public function moveToManual(Request $request, WithdrawalRequest $withdrawal): RedirectResponse
    {
        return $this->attempt(fn () => $this->providerPayouts->moveToManual($request->user(), $withdrawal), 'provider-moved-to-manual');
    }

    public function claim(Request $request, WithdrawalRequest $withdrawal): RedirectResponse
    {
        return $this->attempt(fn () => $this->withdrawals->claim($request->user(), $withdrawal), 'withdrawal-claimed');
    }

    public function markPaid(MarkWithdrawalPaidRequest $request, WithdrawalRequest $withdrawal): RedirectResponse
    {
        return $this->attempt(fn () => $this->withdrawals->markPaid(
            $request->user(),
            $withdrawal,
            $request->string('reference')->toString(),
            $request->filled('payout_amount') ? $request->string('payout_amount')->toString() : null,
        ), 'withdrawal-paid');
    }

    public function reject(RejectWithdrawalRequest $request, WithdrawalRequest $withdrawal): RedirectResponse
    {
        return $this->attempt(fn () => $this->withdrawals->reject(
            $request->user(),
            $withdrawal,
            $request->string('reason')->toString(),
        ), 'withdrawal-rejected');
    }

    public function clearReview(ClearWithdrawalReviewRequest $request, WithdrawalRequest $withdrawal): RedirectResponse
    {
        return $this->attempt(fn () => $this->withdrawals->clearReview(
            $request->user(),
            $withdrawal,
            $request->string('note')->toString(),
        ), 'withdrawal-review-cleared');
    }

    private function attempt(callable $action, string $status): RedirectResponse
    {
        try {
            $action();
        } catch (WithdrawalException $exception) {
            return back()->withErrors(['withdrawal' => $exception->getMessage()]);
        }

        return back()->with('status', $status);
    }
}
