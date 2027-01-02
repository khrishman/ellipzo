<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Campaign\Enums\CampaignStatus;
use App\Domain\Campaign\Enums\SubmissionStatus;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Services\CampaignPresenter;
use App\Domain\Campaign\Services\CampaignService;
use App\Domain\Campaign\Services\WorkerStats;
use App\Domain\Wallet\Services\LedgerBalanceReader;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Http\Controllers\Controller;
use App\Http\Requests\Campaign\ReviewReasonRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Staff campaign review. Every route needs campaigns.moderate
 * (routes/admin.php), and CampaignService re-checks it.
 */
final class CampaignModerationController extends Controller
{
    public function __construct(
        private readonly CampaignService $campaigns,
        private readonly CampaignPresenter $presenter,
        private readonly WalletAccountProvisioner $provisioner,
        private readonly LedgerBalanceReader $balances,
    ) {}

    public function index(Request $request): Response
    {
        $filters = [...array_map(fn (CampaignStatus $s): string => $s->value, CampaignStatus::cases()), 'all'];
        $status = $request->query('status');
        $status = is_string($status) && in_array($status, $filters, true) ? $status : CampaignStatus::PendingReview->value;

        $query = Campaign::query()
            ->with('advertiser:id,name,email')
            ->withCount(['submissions as pending_submissions_count' => fn ($q) => $q->where('status', SubmissionStatus::Pending->value)]);

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        $query = $status === CampaignStatus::PendingReview->value
            ? $query->orderBy('submitted_at')->orderBy('id')
            : $query->orderByDesc('created_at')->orderByDesc('id');

        return Inertia::render('admin/campaigns/index', [
            'campaigns' => $query->limit(100)->get()->map(fn (Campaign $c): array => [
                ...$this->presenter->campaignSummary($c),
                'advertiser' => ['name' => $c->advertiser?->name, 'email' => $c->advertiser?->email],
            ])->values()->all(),
            'filter' => $status,
            'filters' => $filters,
            'statusLabels' => CampaignPresenter::statusOptions(),
        ]);
    }

    public function show(Request $request, Campaign $campaign): Response
    {
        $campaign->load('advertiser:id,name,email');
        $staff = $request->user();
        $accounts = $this->provisioner->provisionUserAccounts($campaign->advertiser);
        $available = $this->balances->currentBalance($accounts->advertisingAvailable)->balance;

        return Inertia::render('admin/campaigns/show', [
            'campaign' => [
                ...$this->presenter->campaignDetail($campaign),
                'advertiser' => ['name' => $campaign->advertiser->name, 'email' => $campaign->advertiser->email],
            ],
            'advertiserBalance' => CampaignPresenter::money($available),
            'balanceCoversBudget' => $available->isGreaterThanOrEqualTo($campaign->budget()),
            'canReview' => $campaign->status === CampaignStatus::PendingReview && $campaign->advertiser_id !== $staff->id,
            'isOwnCampaign' => $campaign->advertiser_id === $staff->id,
            'advertiserRecord' => app(WorkerStats::class)->advertiserReviewRecord($campaign->advertiser_id),
        ]);
    }

    public function approve(Request $request, Campaign $campaign): RedirectResponse
    {
        return $this->attempt(fn () => $this->campaigns->approve($request->user(), $campaign), 'campaign-approved');
    }

    public function reject(ReviewReasonRequest $request, Campaign $campaign): RedirectResponse
    {
        return $this->attempt(fn () => $this->campaigns->reject($request->user(), $campaign, $request->string('reason')->toString()), 'campaign-returned');
    }

    private function attempt(callable $action, string $status): RedirectResponse
    {
        try {
            $action();
        } catch (CampaignException $exception) {
            return back()->withErrors(['campaign' => $exception->getMessage()]);
        }

        return back()->with('status', $status);
    }
}
