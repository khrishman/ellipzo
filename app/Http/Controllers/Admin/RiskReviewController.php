<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Risk\Enums\RiskFlagKind;
use App\Domain\Risk\Enums\RiskFlagStatus;
use App\Domain\Risk\Models\RiskFlag;
use App\Domain\Risk\Services\RiskException;
use App\Domain\Risk\Services\RiskFlagService;
use App\Domain\Risk\Services\RiskPresenter;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Staff review of fraud flags (risk.review, re-checked by
 * RiskFlagService). Flags never ban anyone: staff clear them, or confirm
 * them and then act from the user or payout pages.
 */
final class RiskReviewController extends Controller
{
    private const int PER_PAGE = 25;

    private const array STATUS_FILTERS = ['open', 'cleared', 'confirmed', 'all'];

    public function __construct(
        private readonly RiskFlagService $flags,
        private readonly RiskPresenter $presenter,
    ) {}

    public function index(Request $request): Response
    {
        $status = (string) $request->query('status', 'open');
        $status = in_array($status, self::STATUS_FILTERS, true) ? $status : 'open';
        $kind = RiskFlagKind::tryFrom((string) $request->query('kind', ''));

        $query = RiskFlag::query()->with(['user:id,name,email,account_status', 'reviewer:id,name']);

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        if ($kind !== null) {
            $query->where('kind', $kind->value);
        }

        $page = $query->orderByDesc($status === 'open' ? 'last_seen_at' : 'updated_at')->orderByDesc('id')
            ->paginate(self::PER_PAGE)->withQueryString();

        $open = RiskFlag::query()->where('status', RiskFlagStatus::Open->value);

        return Inertia::render('admin/risk/index', [
            'flags' => $page->getCollection()->map(fn (RiskFlag $f): array => RiskPresenter::flag($f))->values()->all(),
            'pagination' => [
                'currentPage' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
                'total' => $page->total(),
                'previousUrl' => $page->previousPageUrl(),
                'nextUrl' => $page->nextPageUrl(),
            ],
            'totals' => [
                'open' => (clone $open)->count(),
                'holding' => (clone $open)->where('holds_withdrawals', true)->count(),
                'accounts' => (clone $open)->distinct()->count('user_id'),
            ],
            'filters' => ['status' => $status, 'kind' => $kind?->value ?? ''],
            'statusFilters' => self::STATUS_FILTERS,
            'kindOptions' => RiskPresenter::kindOptions(),
            'checks' => RiskPresenter::checks(),
        ]);
    }

    public function show(Request $request, User $user): Response
    {
        return Inertia::render('admin/risk/show', $this->presenter->userDetail($user, $request->user()));
    }

    public function clear(Request $request, RiskFlag $riskFlag): RedirectResponse
    {
        return $this->review($request, fn (string $note) => $this->flags->clear($request->user(), $riskFlag, $note), 'risk-flag-cleared');
    }

    public function confirm(Request $request, RiskFlag $riskFlag): RedirectResponse
    {
        return $this->review($request, fn (string $note) => $this->flags->confirm($request->user(), $riskFlag, $note), 'risk-flag-confirmed');
    }

    /** @param callable(string): mixed $action */
    private function review(Request $request, callable $action, string $status): RedirectResponse
    {
        $validated = $request->validate(['note' => ['required', 'string', 'max:255']]);

        try {
            $action($validated['note']);
        } catch (RiskException $exception) {
            return back()->withErrors(['flag' => $exception->getMessage()]);
        }

        return back()->with('status', $status);
    }
}
