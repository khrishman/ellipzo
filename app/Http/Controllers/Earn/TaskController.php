<?php

declare(strict_types=1);

namespace App\Http\Controllers\Earn;

use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Campaign\Services\CampaignEligibility;
use App\Domain\Campaign\Services\CampaignPresenter;
use App\Domain\Campaign\Services\ProofImageStore;
use App\Domain\Campaign\Services\SubmissionService;
use App\Domain\Campaign\Services\TaskQuery;
use App\Domain\Campaign\Services\WorkerStats;
use App\Domain\Risk\Enums\RiskEvent;
use App\Domain\Risk\Services\RiskSignalRecorder;
use App\Http\Controllers\Controller;
use App\Http\Requests\Campaign\SubmitTaskRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The worker's task list, a task's page, and submitting proof. A task's
 * page is only shown while that task is open to this user, or once they
 * have submitted to it (so they can see what they sent).
 */
final class TaskController extends Controller
{
    public function __construct(
        private readonly TaskQuery $tasks,
        private readonly CampaignEligibility $eligibility,
        private readonly SubmissionService $submissions,
        private readonly CampaignPresenter $presenter,
        private readonly WorkerStats $stats,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $problem = $this->eligibility->workerProblem($user);

        $search = $request->query('q');
        $search = is_string($search) ? mb_substr(trim($search), 0, 100) : '';
        $sort = $request->query('sort');
        $sort = is_string($sort) && in_array($sort, TaskQuery::SORTS, true) ? $sort : 'reward';

        $page = $problem === null ? $this->tasks->pageFor($user, $search, $sort) : null;

        return Inertia::render('tasks/index', [
            'blockedReason' => $problem?->message(),
            'tasks' => $page !== null
                ? collect($page->items())->map(fn (Campaign $c): array => $this->presenter->task($c))->values()->all()
                : [],
            'filters' => ['q' => $search, 'sort' => $sort],
            'pagination' => $page !== null ? [
                'page' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
                'total' => $page->total(),
                'prevUrl' => $page->previousPageUrl(),
                'nextUrl' => $page->nextPageUrl(),
            ] : null,
        ]);
    }

    public function show(Request $request, Campaign $campaign): Response
    {
        $user = $request->user();

        $submission = CampaignSubmission::query()
            ->with(['campaign:id,title', 'images:id,submission_id,position'])
            ->where('campaign_id', $campaign->id)
            ->where('worker_id', $user->id)
            ->first();

        $problem = $this->eligibility->workerProblem($user);
        $available = $problem === null && $this->tasks->isAvailableFor($user, $campaign);

        abort_unless($available || $submission !== null, 404);

        return Inertia::render('tasks/show', [
            'task' => $this->presenter->task($campaign, withInstructions: true),
            'canSubmit' => $available,
            'maxProofImages' => ProofImageStore::maxPerSubmission(),
            'maxProofImageKilobytes' => ProofImageStore::maxKilobytes(),
            // How this advertiser has reviewed proof so far, so workers
            // can judge the task before they spend time on it.
            'advertiserRecord' => $this->stats->advertiserReviewRecord($campaign->advertiser_id),
            'submission' => $submission !== null ? $this->presenter->workerSubmission($submission) : null,
        ]);
    }

    public function submit(SubmitTaskRequest $request, Campaign $campaign): RedirectResponse
    {
        try {
            $this->submissions->submit(
                $request->user(),
                $campaign,
                $request->string('proof_text')->toString(),
                $request->filled('proof_url') ? $request->string('proof_url')->toString() : null,
                $request->proofImages(),
            );
        } catch (CampaignException $exception) {
            return back()->withErrors(['task' => $exception->getMessage()]);
        }

        app(RiskSignalRecorder::class)->record($request->user(), RiskEvent::TaskSubmitted, $request);

        return redirect()->route('tasks.show', $campaign)->with('status', 'submission-sent');
    }

    /** New proof after the advertiser asked for changes. */
    public function resubmit(SubmitTaskRequest $request, Campaign $campaign): RedirectResponse
    {
        $submission = CampaignSubmission::query()
            ->where('campaign_id', $campaign->id)
            ->where('worker_id', $request->user()->id)
            ->first();

        abort_if($submission === null, 404);

        try {
            $this->submissions->resubmit(
                $request->user(),
                $submission,
                $request->string('proof_text')->toString(),
                $request->filled('proof_url') ? $request->string('proof_url')->toString() : null,
                $request->proofImages(),
            );
        } catch (CampaignException $exception) {
            return back()->withErrors(['task' => $exception->getMessage()]);
        }

        return redirect()->route('tasks.show', $campaign)->with('status', 'submission-resent');
    }
}
