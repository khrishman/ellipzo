<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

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
 * Staff submission review, for disputes or advertisers who don't review
 * in time. Every route needs submissions.moderate (routes/admin.php),
 * and SubmissionService re-checks it.
 */
final class SubmissionModerationController extends Controller
{
    private const array FILTERS = ['pending', 'revision_requested', 'approved', 'rejected', 'all'];

    public function __construct(
        private readonly SubmissionService $submissions,
        private readonly CampaignPresenter $presenter,
    ) {}

    public function index(Request $request): Response
    {
        $status = $request->query('status');
        $status = is_string($status) && in_array($status, self::FILTERS, true) ? $status : 'pending';

        $query = CampaignSubmission::query()->with(['campaign:id,title,advertiser_id', 'worker:id,name,email', 'worker.profile:user_id,username', 'images:id,submission_id,position']);

        $query = match ($status) {
            'pending' => $query->where('status', SubmissionStatus::Pending->value)->orderBy('review_due_at')->orderBy('id'),
            'revision_requested' => $query->where('status', SubmissionStatus::RevisionRequested->value)->orderBy('revision_due_at')->orderBy('id'),
            'all' => $query->orderByDesc('created_at')->orderByDesc('id'),
            default => $query->where('status', $status)->orderByDesc('reviewed_at')->orderByDesc('id'),
        };

        return Inertia::render('admin/submissions/index', [
            'submissions' => $this->presenter->reviewSubmissions($query->limit(100)->get(), asStaff: true),
            'filter' => $status,
            'filters' => self::FILTERS,
        ]);
    }

    public function approve(Request $request, CampaignSubmission $submission): RedirectResponse
    {
        return $this->attempt(fn () => $this->submissions->approve($request->user(), $submission), 'submission-approved');
    }

    public function reject(ReviewReasonRequest $request, CampaignSubmission $submission): RedirectResponse
    {
        return $this->attempt(fn () => $this->submissions->reject($request->user(), $submission, $request->string('reason')->toString()), 'submission-rejected');
    }

    public function revise(ReviewReasonRequest $request, CampaignSubmission $submission): RedirectResponse
    {
        return $this->attempt(fn () => $this->submissions->requestRevision($request->user(), $submission, $request->string('reason')->toString()), 'submission-sent-back');
    }

    /** Approve or reject many at once; SubmissionService checks each one. */
    public function bulk(BulkReviewRequest $request): RedirectResponse
    {
        $result = $this->submissions->reviewMany($request->user(), $request->ids(), $request->approving(), $request->reason());

        return back()->with('status', 'submissions-reviewed')->with('bulkResult', $result);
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
