<?php

declare(strict_types=1);

namespace App\Http\Controllers\Advertise;

use App\Domain\Campaign\Enums\WorkerListType;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Campaign\Models\AdvertiserWorkerListEntry;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Campaign\Services\CampaignPresenter;
use App\Domain\Campaign\Services\WorkerListService;
use App\Domain\Campaign\Services\WorkerStats;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * An advertiser's blocked and favourite workers. Workers are added from a
 * submission to one of the advertiser's own campaigns (answering 404 for
 * anyone else's), so advertisers never handle user ids or look people up.
 * Advertisers see a worker's username, level and approval rate only.
 */
final class WorkerListController extends Controller
{
    public function __construct(
        private readonly WorkerListService $lists,
        private readonly WorkerStats $stats,
    ) {}

    public function index(Request $request): Response
    {
        $entries = AdvertiserWorkerListEntry::query()
            ->with(['worker:id', 'worker.profile:user_id,username'])
            ->where('advertiser_id', $request->user()->id)
            ->orderBy('list')
            ->orderByDesc('updated_at')
            ->limit(500)
            ->get();

        $stats = $this->stats->forMany($entries->pluck('worker_id')->map(fn ($id): int => (int) $id)->all());

        return Inertia::render('advertise/workers/index', [
            'entries' => $entries->map(fn (AdvertiserWorkerListEntry $e): array => [
                'id' => $e->id,
                'list' => $e->list->value,
                'username' => $e->worker?->profile?->username,
                'stats' => isset($stats[$e->worker_id]) ? CampaignPresenter::workerStats($stats[$e->worker_id]) : null,
                'addedAt' => CampaignPresenter::date($e->updated_at),
            ])->values()->all(),
            'levels' => WorkerStats::levelOptions(),
        ]);
    }

    public function store(Request $request, CampaignSubmission $submission): RedirectResponse
    {
        abort_unless($submission->campaign()->where('advertiser_id', $request->user()->id)->exists(), 404);

        $validated = $request->validate([
            'list' => ['required', Rule::enum(WorkerListType::class)],
        ]);

        try {
            $this->lists->addFromSubmission($request->user(), $submission, WorkerListType::from($validated['list']));
        } catch (CampaignException $exception) {
            return back()->withErrors(['workers' => $exception->getMessage()]);
        }

        return back()->with('status', 'worker-listed');
    }

    public function destroy(Request $request, AdvertiserWorkerListEntry $entry): RedirectResponse
    {
        abort_unless($entry->advertiser_id === $request->user()->id, 404);

        $this->lists->remove($request->user(), $entry);

        return back()->with('status', 'worker-unlisted');
    }
}
