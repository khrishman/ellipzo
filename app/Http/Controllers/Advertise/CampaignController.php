<?php

declare(strict_types=1);

namespace App\Http\Controllers\Advertise;

use App\Domain\Admin\Exports\CsvExports;
use App\Domain\Campaign\Enums\SubmissionStatus;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Campaign\Services\CampaignEligibility;
use App\Domain\Campaign\Services\CampaignPresenter;
use App\Domain\Campaign\Services\CampaignService;
use App\Domain\Campaign\Services\PlatformFeePolicy;
use App\Domain\Campaign\Services\ProofImageStore;
use App\Domain\Campaign\Services\SubmissionService;
use App\Domain\Campaign\Services\WorkerStats;
use App\Domain\Wallet\Services\LedgerBalanceReader;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Http\Controllers\Controller;
use App\Http\Requests\Campaign\CampaignFormRequest;
use App\Http\Requests\Campaign\LiveCampaignRequest;
use App\Models\CountryCapability;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * An advertiser's own campaigns. Every campaign route answers 404 for
 * anyone but the campaign's advertiser, so ids can't be probed.
 */
final class CampaignController extends Controller
{
    public function __construct(
        private readonly CampaignService $campaigns,
        private readonly CampaignEligibility $eligibility,
        private readonly CampaignPresenter $presenter,
        private readonly WalletAccountProvisioner $provisioner,
        private readonly LedgerBalanceReader $balances,
        private readonly PlatformFeePolicy $fees,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        $campaigns = Campaign::query()
            ->where('advertiser_id', $user->id)
            ->withCount(['submissions as pending_submissions_count' => fn ($q) => $q->where('status', SubmissionStatus::Pending->value)])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return Inertia::render('advertise/campaigns/index', [
            'balances' => $this->advertisingBalances($user),
            'blockedReason' => $this->eligibility->advertiserProblem($user)?->message(),
            'campaigns' => $campaigns->map(fn (Campaign $c): array => $this->presenter->campaignSummary($c))->values()->all(),
        ]);
    }

    public function create(Request $request): Response|RedirectResponse
    {
        if ($this->eligibility->advertiserProblem($request->user()) !== null) {
            return redirect()->route('advertise.campaigns.index');
        }

        return Inertia::render('advertise/campaigns/form', [
            'campaign' => null,
            'values' => null,
            'countryOptions' => $this->countryOptions(),
            'limits' => $this->limits(),
        ]);
    }

    public function store(CampaignFormRequest $request): RedirectResponse
    {
        try {
            $campaign = $this->campaigns->create($request->user(), $request->toInput());
        } catch (CampaignException $exception) {
            return back()->withErrors(['campaign' => $exception->getMessage()])->withInput();
        }

        return redirect()->route('advertise.campaigns.show', $campaign)->with('status', 'campaign-created');
    }

    public function show(Request $request, Campaign $campaign): Response
    {
        $this->assertOwner($request->user(), $campaign);

        $submissions = CampaignSubmission::query()
            ->with(['campaign:id,title', 'worker:id', 'worker.profile:user_id,username', 'images:id,submission_id,position'])
            ->where('campaign_id', $campaign->id)
            ->orderByRaw("case when status = 'pending' then 0 else 1 end")
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();

        return Inertia::render('advertise/campaigns/show', [
            'campaign' => $this->presenter->campaignDetail($campaign),
            'actions' => $this->presenter->ownerActions($campaign),
            'submissions' => $this->presenter->reviewSubmissions($submissions, asStaff: false, advertiserId: $request->user()->id),
        ]);
    }

    public function edit(Request $request, Campaign $campaign): Response
    {
        $this->assertOwner($request->user(), $campaign);

        return Inertia::render('advertise/campaigns/form', [
            'campaign' => ['id' => $campaign->id, 'status' => $campaign->status->value, 'reviewNote' => $campaign->review_note],
            'values' => $this->presenter->formValues($campaign),
            'countryOptions' => $this->countryOptions(),
            'limits' => $this->limits(),
        ]);
    }

    public function update(CampaignFormRequest $request, Campaign $campaign): RedirectResponse
    {
        $this->assertOwner($request->user(), $campaign);

        return $this->attempt(fn () => $this->campaigns->update($request->user(), $campaign, $request->toInput()), $campaign, 'campaign-updated');
    }

    /** Add slots, move the end date, or change who may do a live campaign. */
    public function editLive(Request $request, Campaign $campaign): Response|RedirectResponse
    {
        $user = $request->user();
        $this->assertOwner($user, $campaign);

        if (! $campaign->isLive()) {
            return redirect()->route('advertise.campaigns.show', $campaign);
        }

        return Inertia::render('advertise/campaigns/live', [
            'campaign' => $this->presenter->campaignDetail($campaign),
            'values' => $this->presenter->liveFormValues($campaign),
            'balances' => $this->advertisingBalances($user),
            'countryOptions' => $this->countryOptions(),
            'limits' => [
                'maxTopUpSlots' => min(
                    (int) config('campaigns.max_top_up_slots', 10000),
                    max(0, (int) config('campaigns.max_slots') - $campaign->slots),
                ),
                'levels' => WorkerStats::levelOptions(),
            ],
        ]);
    }

    public function updateLive(LiveCampaignRequest $request, Campaign $campaign): RedirectResponse
    {
        $this->assertOwner($request->user(), $campaign);

        try {
            $this->campaigns->changeLive($request->user(), $campaign, $request->toChanges());
        } catch (CampaignException $exception) {
            return back()->withErrors(['campaign' => $exception->getMessage()])->withInput();
        }

        return redirect()->route('advertise.campaigns.show', $campaign)->with('status', 'campaign-changed');
    }

    /**
     * Every submission to the campaign as CSV: worker username, status,
     * proof and review. No names or emails.
     */
    public function exportSubmissions(Request $request, Campaign $campaign): StreamedResponse
    {
        $this->assertOwner($request->user(), $campaign);

        $filename = sprintf('campaign-%s-submissions.csv', $campaign->id);

        return response()->streamDownload(function () use ($campaign): void {
            $out = fopen('php://output', 'wb');
            fputcsv($out, ['submission_id', 'worker', 'status', 'reward_usd', 'proof_text', 'proof_url', 'submitted_at', 'reviewed_at', 'rejection_reason'], escape: '');

            CampaignSubmission::query()
                ->with(['worker:id', 'worker.profile:user_id,username'])
                ->where('campaign_id', $campaign->id)
                ->orderBy('created_at')
                ->orderBy('id')
                ->lazy(500)
                ->each(function (CampaignSubmission $s) use ($out): void {
                    fputcsv($out, array_map(CsvExports::cell(...), [
                        $s->id,
                        $s->worker?->profile?->username,
                        $s->status->value,
                        $s->workerAmount()->toDecimalString(),
                        $s->proof_text,
                        $s->proof_url,
                        CampaignPresenter::date($s->created_at),
                        CampaignPresenter::date($s->reviewed_at),
                        $s->rejection_reason,
                    ]), escape: '');
                });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /** Copy a campaign into a new draft, to run it again. */
    public function duplicate(Request $request, Campaign $campaign): RedirectResponse
    {
        $this->assertOwner($request->user(), $campaign);

        try {
            $copy = $this->campaigns->duplicate($request->user(), $campaign);
        } catch (CampaignException $exception) {
            return back()->withErrors(['campaign' => $exception->getMessage()]);
        }

        return redirect()->route('advertise.campaigns.edit', $copy)->with('status', 'campaign-duplicated');
    }

    public function submit(Request $request, Campaign $campaign): RedirectResponse
    {
        $this->assertOwner($request->user(), $campaign);

        return $this->attempt(fn () => $this->campaigns->submitForReview($request->user(), $campaign), $campaign, 'campaign-submitted');
    }

    public function pause(Request $request, Campaign $campaign): RedirectResponse
    {
        $this->assertOwner($request->user(), $campaign);

        return $this->attempt(fn () => $this->campaigns->pause($request->user(), $campaign), $campaign, 'campaign-paused');
    }

    public function resume(Request $request, Campaign $campaign): RedirectResponse
    {
        $this->assertOwner($request->user(), $campaign);

        return $this->attempt(fn () => $this->campaigns->resume($request->user(), $campaign), $campaign, 'campaign-resumed');
    }

    public function finish(Request $request, Campaign $campaign): RedirectResponse
    {
        $this->assertOwner($request->user(), $campaign);

        return $this->attempt(fn () => $this->campaigns->finish($request->user(), $campaign), $campaign, 'campaign-finished');
    }

    private function attempt(callable $action, Campaign $campaign, string $status): RedirectResponse
    {
        try {
            $action();
        } catch (CampaignException $exception) {
            return back()->withErrors(['campaign' => $exception->getMessage()]);
        }

        return redirect()->route('advertise.campaigns.show', $campaign)->with('status', $status);
    }

    private function assertOwner(User $user, Campaign $campaign): void
    {
        abort_unless($campaign->advertiser_id === $user->id, 404);
    }

    /**
     * @return array<string, array{atomic: string, formatted: string, currency: string}>
     */
    private function advertisingBalances(User $user): array
    {
        $accounts = $this->provisioner->provisionUserAccounts($user);

        return [
            'available' => CampaignPresenter::money($this->balances->currentBalance($accounts->advertisingAvailable)->balance),
            'reserved' => CampaignPresenter::money($this->balances->currentBalance($accounts->advertisingReserved)->balance),
        ];
    }

    /**
     * Countries a campaign can target: the ones open for earning.
     *
     * @return list<array{code: string, name: string}>
     */
    private function countryOptions(): array
    {
        return CountryCapability::query()
            ->where('earning_enabled', true)
            ->join('countries', 'countries.code', '=', 'country_capabilities.country_code')
            ->orderBy('countries.name')
            ->get(['countries.code', 'countries.name'])
            ->map(fn ($row): array => ['code' => $row->code, 'name' => $row->name])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function limits(): array
    {
        $fee = $this->fees->current();

        return [
            'minReward' => (string) config('campaigns.min_reward'),
            'maxReward' => (string) config('campaigns.max_reward'),
            'maxSlots' => (int) config('campaigns.max_slots'),
            'reviewDays' => [
                'default' => SubmissionService::reviewDays(),
                'min' => SubmissionService::clampReviewDays(0),
                'max' => SubmissionService::clampReviewDays(PHP_INT_MAX),
            ],
            'maxProofImages' => ProofImageStore::maxPerSubmission(),
            'levels' => WorkerStats::levelOptions(),
            'platformFee' => [
                'basisPoints' => $fee->basisPoints,
                'percent' => $fee->percent(),
                'mode' => $fee->mode->value,
            ],
        ];
    }
}
