<?php

declare(strict_types=1);

namespace App\Http\Controllers\Earn;

use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Campaign\Services\CampaignPresenter;
use App\Domain\Campaign\Services\WorkerStats;
use App\Domain\Wallet\Services\LedgerBalanceReader;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The worker's own submissions, task-reward balances and worker level. */
final class MySubmissionsController extends Controller
{
    public function __construct(
        private readonly CampaignPresenter $presenter,
        private readonly WalletAccountProvisioner $provisioner,
        private readonly LedgerBalanceReader $balances,
        private readonly WorkerStats $stats,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $accounts = $this->provisioner->provisionUserAccounts($user);

        $submissions = CampaignSubmission::query()
            ->with('campaign:id,title')
            ->where('worker_id', $user->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return Inertia::render('submissions/index', [
            'balances' => [
                'pending' => CampaignPresenter::money($this->balances->currentBalance($accounts->earningPending)->balance),
                'available' => CampaignPresenter::money($this->balances->currentBalance($accounts->earningAvailable)->balance),
            ],
            'stats' => $this->stats->for($user->id)->toArray(),
            'levels' => WorkerStats::levelOptions(),
            'submissions' => $submissions->map(fn (CampaignSubmission $s): array => $this->presenter->workerSubmission($s))->values()->all(),
        ]);
    }
}
