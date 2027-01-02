<?php

declare(strict_types=1);

namespace App\Http\Controllers\Advertise;

use App\Domain\Campaign\Enums\SubmissionStatus;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Campaign\Services\CampaignPresenter;
use App\Domain\Campaign\Services\SubmissionService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Campaign\BulkReviewRequest;
use App\Http\Requests\Campaign\ReviewReasonRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Submissions waiting on the advertiser, across all their campaigns.
 * Approve and reject answer 404 unless the submission belongs to one of
 * the advertiser's own campaigns; SubmissionService checks again.
 */
final class SubmissionReviewController extends Controller
{
    public function __construct(
        private readonly SubmissionService $submissions,
        private readonly CampaignPresenter $presenter,
    ) {}

    public function index(Request $request): Response
    {
        $pending = CampaignSubmission::query()
            ->with(['campaign:id,title,advertiser_id', 'worker:id', 'worker.profile:user_id,username', 'images:id,submission_id,position'])
            ->where('status', SubmissionStatus::Pending->value)
            ->whereHas('campaign', fn ($q) => $q->where('advertiser_id', $request->user()->id))
            ->orderBy('review_due_at')
            ->orderBy('id')
            ->limit(100)
            ->get();

        return Inertia::render('advertise/reviews/index', [
            'submissions' => $this->presenter->reviewSubmissions($pending, asStaff: false, advertiserId: $request->user()->id),
        ]);
    }

    public function approve(Request $request, CampaignSubmission $submission): RedirectResponse
    {
        $this->assertOwnCampaign($request, $submission);

        return $this->attempt(fn () => $this->submissions->approve($request->user(), $submission), 'submission-approved');
    }

    public function reject(ReviewReasonRequest $request, CampaignSubmission $submission): RedirectResponse
    {
        $this->assertOwnCampaign($request, $submission);

        return $this->attempt(fn () => $this->submissions->reject($request->user(), $submission, $request->string('reason')->toString()), 'submission-rejected');
    }

    public function revise(ReviewReasonRequest $request, CampaignSubmission $submission): RedirectResponse
    {
        $this->assertOwnCampaign($request, $submission);

        return $this->attempt(fn () => $this->submissions->requestRevision($request->user(), $submission, $request->string('reason')->toString()), 'submission-sent-back');
    }

    /**
     * Approve or reject many at once. Ids that aren't pending submissions
     * to this advertiser's own campaigns are skipped.
     */
    public function bulk(BulkReviewRequest $request): RedirectResponse
    {
        $ownIds = CampaignSubmission::query()
            ->whereIn('id', $request->ids())
            ->whereHas('campaign', fn ($q) => $q->where('advertiser_id', $request->user()->id))
            ->pluck('id')
            ->all();

        $result = $this->submissions->reviewMany($request->user(), $ownIds, $request->approving(), $request->reason());
        $result['skipped'] += count($request->ids()) - count($ownIds);

        return back()->with('status', 'submissions-reviewed')->with('bulkResult', $result);
    }

    private function assertOwnCampaign(Request $request, CampaignSubmission $submission): void
    {
        abort_unless($submission->campaign()->where('advertiser_id', $request->user()->id)->exists(), 404);
    }

    private function attempt(callable $action, string $status): RedirectResponse
    {
        try {
            $action();
        } catch (CampaignException $exception) {
            return back()->withErrors(['review' => $exception->getMessage()]);
        }

        return back()->with('status', $status);
    }
}
