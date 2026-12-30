<?php

declare(strict_types=1);

namespace App\Http\Controllers\Advertise;

use App\Domain\Campaign\Enums\CampaignStatus;
use App\Domain\Campaign\Enums\SubmissionStatus;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Campaign\Services\AdvertiserReadiness;
use App\Domain\Campaign\Services\CampaignPresenter;
use App\Domain\Campaign\Services\PlatformFeePolicy;
use App\Domain\Wallet\Services\LedgerBalanceReader;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The advertising home page: balances, campaign counts, submissions
 * waiting for review, recent campaigns, and a checklist of anything
 * still stopping the advertiser from creating or funding a campaign.
 */
final class AdvertiseOverviewController extends Controller
{
    public function __construct(
        private readonly AdvertiserReadiness $readiness,
        private readonly CampaignPresenter $presenter,
        private readonly WalletAccountProvisioner $provisioner,
        private readonly LedgerBalanceReader $balances,
        private readonly PlatformFeePolicy $fees,
    ) {}

    /**
     * Public /advertise: signed-in users go straight to their overview,
     * visitors see what advertising on Ellipzo is.
     */
    public function landing(Request $request): Response|RedirectResponse
    {
        if ($request->user() !== null) {
            return redirect()->route('advertise.overview');
        }

        $terms = $this->fees->current();

        return Inertia::render('public/advertise', [
            'platformFeePercent' => rtrim(rtrim($terms->percent(), '0'), '.'),
            'platformFeeMode' => $terms->mode->value,
        ]);
    }

    public function show(Request $request): Response
    {
        $user = $request->user();
        $accounts = $this->provisioner->provisionUserAccounts($user);

        $statusCounts = Campaign::query()
            ->where('advertiser_id', $user->id)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->toBase()
            ->pluck('total', 'status');

        $counts = [];
        foreach (CampaignStatus::cases() as $status) {
            $counts[$status->value] = (int) ($statusCounts[$status->value] ?? 0);
        }

        $pendingReviews = CampaignSubmission::query()
            ->where('status', SubmissionStatus::Pending->value)
            ->whereHas('campaign', fn ($q) => $q->where('advertiser_id', $user->id))
            ->count();

        $recent = Campaign::query()
            ->where('advertiser_id', $user->id)
            ->withCount(['submissions as pending_submissions_count' => fn ($q) => $q->where('status', SubmissionStatus::Pending->value)])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        return Inertia::render('advertise/overview', [
            'balances' => [
                'available' => CampaignPresenter::money($this->balances->currentBalance($accounts->advertisingAvailable)->balance),
                'reserved' => CampaignPresenter::money($this->balances->currentBalance($accounts->advertisingReserved)->balance),
            ],
            'counts' => $counts,
            'pendingReviews' => $pendingReviews,
            'recentCampaigns' => $recent->map(fn (Campaign $c): array => $this->presenter->campaignSummary($c))->values()->all(),
            'readiness' => $this->readiness->for($user),
        ]);
    }
}
