<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Wallet\Enums\DepositStatus;
use App\Domain\Wallet\Exceptions\DepositException;
use App\Domain\Wallet\Models\DepositRequest;
use App\Domain\Wallet\Services\DepositPresenter;
use App\Domain\Wallet\Services\DepositService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ApproveDepositRequest;
use App\Http\Requests\Admin\RejectDepositRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The staff deposit queue. "open" is what needs staff (pending and
 * being checked); online payments still with the gateway are under
 * "awaiting_payment", and staff can ask the gateway again about any
 * online deposit that isn't settled. Viewing (and opening proof screenshots) needs
 * deposits.review; claiming, approving and rejecting need
 * deposits.approve (routes/admin.php), and DepositService re-checks that
 * permission itself.
 */
final class DepositQueueController extends Controller
{
    private const array FILTERS = ['open', 'awaiting_payment', 'approved', 'failed', 'rejected', 'cancelled', 'all'];

    public function __construct(
        private readonly DepositService $deposits,
        private readonly DepositPresenter $presenter,
    ) {}

    public function index(Request $request): Response
    {
        $status = $request->query('status');
        $status = is_string($status) && in_array($status, self::FILTERS, true) ? $status : 'open';

        $query = DepositRequest::query()->with(['user:id,name,email', 'claimer:id,name', 'processor:id,name']);

        $query = match ($status) {
            'open' => $query->whereIn('status', [DepositStatus::Pending->value, DepositStatus::Processing->value])
                ->orderBy('created_at')->orderBy('id'),
            'all' => $query->orderByDesc('created_at')->orderByDesc('id'),
            default => $query->where('status', $status)->orderByDesc('created_at')->orderByDesc('id'),
        };

        return Inertia::render('admin/deposits/index', [
            'deposits' => $this->presenter->presentQueue($query->limit(100)->get(), $request->user()),
            'filter' => $status,
            'filters' => self::FILTERS,
            'canProcess' => $request->user()->can(DepositService::PERMISSION_PROCESS),
            'defaultRate' => $this->deposits->defaultRate(),
        ]);
    }

    public function claim(Request $request, DepositRequest $deposit): RedirectResponse
    {
        return $this->attempt(fn () => $this->deposits->claim($request->user(), $deposit), 'deposit-claimed');
    }

    public function approve(ApproveDepositRequest $request, DepositRequest $deposit): RedirectResponse
    {
        return $this->attempt(fn () => $this->deposits->approve(
            $request->user(),
            $deposit,
            $request->filled('received_amount') ? $request->string('received_amount')->toString() : null,
            $request->filled('exchange_rate') ? $request->string('exchange_rate')->toString() : null,
        ), 'deposit-approved');
    }

    /**
     * Asks the gateway again about an online deposit. Credits it if the
     * gateway now confirms the payment.
     */
    public function check(Request $request, DepositRequest $deposit): RedirectResponse
    {
        abort_unless($deposit->isOnline(), 404);

        return $this->attempt(fn () => $this->deposits->checkOnline($deposit, $request->user()), 'deposit-checked');
    }

    public function reject(RejectDepositRequest $request, DepositRequest $deposit): RedirectResponse
    {
        return $this->attempt(fn () => $this->deposits->reject(
            $request->user(),
            $deposit,
            $request->string('reason')->toString(),
        ), 'deposit-rejected');
    }

    /**
     * Streams the advertiser's payment screenshot from the private disk.
     * Only the three image types DepositService accepts are ever stored,
     * and the response forbids content sniffing.
     */
    public function proof(DepositRequest $deposit): StreamedResponse
    {
        $disk = Storage::disk($this->deposits->proofDisk());

        abort_if($deposit->proof_path === null || ! $disk->exists($deposit->proof_path), 404);

        return $disk->response($deposit->proof_path, 'deposit-'.$deposit->id.'.'.pathinfo($deposit->proof_path, PATHINFO_EXTENSION), [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'",
        ]);
    }

    private function attempt(callable $action, string $status): RedirectResponse
    {
        try {
            $action();
        } catch (DepositException $exception) {
            return back()->withErrors(['deposit' => $exception->getMessage()]);
        }

        return back()->with('status', $status);
    }
}
