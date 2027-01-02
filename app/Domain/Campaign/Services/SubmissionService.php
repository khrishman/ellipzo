<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Services;

use App\Domain\Campaign\Enums\CampaignErrorCode;
use App\Domain\Campaign\Enums\CampaignStatus;
use App\Domain\Campaign\Enums\SubmissionStatus;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Notification\Services\Notifier;
use App\Domain\Referral\Models\Referral;
use App\Domain\Referral\Services\ReferralCommissions;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The only code that creates task submissions or reviews them.
 *
 * Lock order is always campaign row, then submission row, then (inside
 * LedgerPostingEngine) wallet accounts, so concurrent submits and
 * reviews on one campaign queue up instead of deadlocking.
 *
 * Fraud guards: one submission per worker per campaign (checked, and
 * enforced by a unique key), slots are claimed under the campaign lock so
 * they can't be oversold, an advertiser can't do their own tasks, workers
 * the advertiser blocked (or below the campaign's level) can't submit, and
 * nobody can review their own submission. Staff can't moderate tasks of
 * a campaign they own (they review those as its advertiser instead).
 *
 * Review deadline: each pending proof has review_due_at (the campaign's
 * review_days after it was sent). approveOverdue() approves and pays
 * proofs past it, with no reviewer, exactly as a person's approval would.
 * An advertiser (or moderator) can send a pending proof back once with a
 * note; the worker keeps the slot and has revision_days to resubmit, or
 * expireRevisions() rejects it and frees the slot.
 */
final class SubmissionService
{
    public const string PERMISSION_MODERATE = 'submissions.moderate';

    private const string AUDIT_ENTITY_TYPE = 'campaign_submission';

    public function __construct(
        private readonly CampaignEligibility $eligibility,
        private readonly CampaignLedger $ledger,
        private readonly CampaignService $campaigns,
        private readonly ReferralCommissions $referralCommissions,
        private readonly Notifier $notifier,
        private readonly ProofImageStore $images,
        private readonly WorkerListService $workerLists,
    ) {}

    /**
     * @param  list<UploadedFile>  $images
     */
    public function submit(User $worker, Campaign $campaign, string $proofText, ?string $proofUrl, array $images = []): CampaignSubmission
    {
        $this->eligibility->assertCanWork($worker);
        $this->images->assertValid($images, $campaign->proof_images_required);

        $countryCode = $worker->profile?->country_code;

        try {
            return $this->images->storeWhile($images, self::imageDirectory($campaign->id), fn (array $stored): CampaignSubmission => DB::transaction(function () use ($worker, $campaign, $proofText, $proofUrl, $countryCode, $stored): CampaignSubmission {
                $locked = Campaign::query()->whereKey($campaign->getKey())->lockForUpdate()->first();

                if ($locked === null) {
                    throw CampaignException::because(CampaignErrorCode::NotOpen);
                }

                if ($locked->advertiser_id === $worker->id) {
                    throw CampaignException::because(CampaignErrorCode::OwnCampaign);
                }

                if ($locked->status !== CampaignStatus::Active || ! $locked->hasStarted() || $locked->hasEnded()) {
                    throw CampaignException::because(CampaignErrorCode::NotOpen);
                }

                if (! $this->targetsCountry($locked, $countryCode)) {
                    throw CampaignException::because(CampaignErrorCode::CountryNotTargeted);
                }

                $audienceProblem = $this->workerLists->problemFor($locked, $worker);

                if ($audienceProblem !== null) {
                    throw CampaignException::because($audienceProblem);
                }

                if (CampaignSubmission::query()->where('campaign_id', $locked->id)->where('worker_id', $worker->id)->exists()) {
                    throw CampaignException::because(CampaignErrorCode::AlreadySubmitted);
                }

                if ($locked->slotsLeft() < 1) {
                    throw CampaignException::because(CampaignErrorCode::NoSlotsLeft);
                }

                if (count($stored) < $locked->proof_images_required) {
                    throw CampaignException::because(CampaignErrorCode::ProofImagesRequired);
                }

                if ($locked->daily_limit !== null && $locked->submissionsToday() >= $locked->daily_limit) {
                    throw CampaignException::because(CampaignErrorCode::DailyLimitReached);
                }

                $submission = new CampaignSubmission;
                $submission->campaign_id = $locked->id;
                $submission->worker_id = $worker->id;
                $submission->status = SubmissionStatus::Pending;
                $submission->proof_text = trim($proofText);
                $submission->proof_url = $proofUrl !== null && trim($proofUrl) !== '' ? trim($proofUrl) : null;
                $submission->reward_atomic = $locked->reward_atomic;
                $submission->worker_amount_atomic = $locked->workerReward()->atomic();
                $submission->platform_fee_atomic = $locked->platform_fee_atomic;
                $submission->review_due_at = self::reviewDueAt($locked);
                $submission->save();

                $this->images->attach($submission, $stored);

                $locked->slots_claimed++;
                $locked->save();

                $this->notifier->submissionReceived($locked);

                return $submission;
            }));
        } catch (UniqueConstraintViolationException $exception) {
            throw CampaignException::because(CampaignErrorCode::AlreadySubmitted, $exception);
        }
    }

    public function approve(User $reviewer, CampaignSubmission $submission): CampaignSubmission
    {
        return DB::transaction(function () use ($reviewer, $submission): CampaignSubmission {
            [$campaign, $locked] = $this->lockForReview($submission);
            $asStaff = $this->authorizeReviewer($reviewer, $campaign, $locked);
            $before = $this->auditState($locked);

            $this->approveLocked($campaign, $locked, $reviewer);

            if ($asStaff) {
                $this->audit($reviewer, 'submission.approved', $locked, $before, 'Submission approved by staff.');
            }

            return $locked;
        });
    }

    public function reject(User $reviewer, CampaignSubmission $submission, string $reason): CampaignSubmission
    {
        $reason = trim($reason);

        return DB::transaction(function () use ($reviewer, $submission, $reason): CampaignSubmission {
            [$campaign, $locked] = $this->lockForReview($submission);
            $asStaff = $this->authorizeReviewer($reviewer, $campaign, $locked);
            $before = $this->auditState($locked);

            $this->rejectLocked($campaign, $locked, $reviewer, $reason);

            if ($asStaff) {
                $this->audit($reviewer, 'submission.rejected', $locked, $before, $reason);
            }

            return $locked;
        });
    }

    /**
     * Sends a pending proof back to the worker once, with a note saying
     * what to change. The worker keeps the slot (and its share of the
     * reservation) until they resubmit or the revision deadline passes.
     */
    public function requestRevision(User $reviewer, CampaignSubmission $submission, string $note): CampaignSubmission
    {
        $note = trim($note);

        return DB::transaction(function () use ($reviewer, $submission, $note): CampaignSubmission {
            [$campaign, $locked] = $this->lockForReview($submission);
            $asStaff = $this->authorizeReviewer($reviewer, $campaign, $locked);

            if ($locked->revision_count >= 1) {
                throw CampaignException::because(CampaignErrorCode::RevisionUsed);
            }

            $before = $this->auditState($locked);
            $now = Carbon::now();

            $locked->status = SubmissionStatus::RevisionRequested;
            $locked->revision_count++;
            $locked->revision_note = $note;
            $locked->revision_requested_at = $now;
            $locked->revision_due_at = $now->copy()->addDays(self::revisionDays());
            $locked->review_due_at = null;
            $locked->save();

            if ($asStaff) {
                $this->audit($reviewer, 'submission.revision_requested', $locked, $before, $note);
            }

            $this->notifier->submissionRevisionRequested($locked, $campaign);

            return $locked;
        });
    }

    /**
     * The worker's new proof after a revision request. It replaces the
     * old text, link and screenshots and starts a fresh review deadline.
     * Allowed even if the campaign has since been paused or finished,
     * because the worker's slot is still reserved for them.
     *
     * @param  list<UploadedFile>  $images
     */
    public function resubmit(User $worker, CampaignSubmission $submission, string $proofText, ?string $proofUrl, array $images = []): CampaignSubmission
    {
        $this->eligibility->assertCanWork($worker);

        if ($submission->worker_id !== $worker->id) {
            throw CampaignException::because(CampaignErrorCode::NotAllowed);
        }

        $required = (int) Campaign::query()->whereKey($submission->campaign_id)->value('proof_images_required');
        $this->images->assertValid($images, $required);

        return $this->images->storeWhile($images, self::imageDirectory($submission->campaign_id), fn (array $stored): CampaignSubmission => DB::transaction(function () use ($worker, $submission, $proofText, $proofUrl, $stored): CampaignSubmission {
            $campaign = Campaign::query()->whereKey($submission->campaign_id)->lockForUpdate()->first();
            $locked = CampaignSubmission::query()->whereKey($submission->getKey())->lockForUpdate()->first();

            if ($campaign === null || $locked === null || $locked->worker_id !== $worker->id || $locked->status !== SubmissionStatus::RevisionRequested) {
                throw CampaignException::because(CampaignErrorCode::InvalidState);
            }

            if ($locked->revision_due_at !== null && $locked->revision_due_at->lte(Carbon::now())) {
                throw CampaignException::because(CampaignErrorCode::RevisionExpired);
            }

            if (count($stored) < $campaign->proof_images_required) {
                throw CampaignException::because(CampaignErrorCode::ProofImagesRequired);
            }

            $locked->status = SubmissionStatus::Pending;
            $locked->proof_text = trim($proofText);
            $locked->proof_url = $proofUrl !== null && trim($proofUrl) !== '' ? trim($proofUrl) : null;
            $locked->resubmitted_at = Carbon::now();
            $locked->revision_due_at = null;
            $locked->review_due_at = self::reviewDueAt($campaign);
            $locked->save();

            $this->images->attach($locked, $stored);

            $this->notifier->submissionReceived($campaign);

            return $locked;
        }));
    }

    /**
     * Approves and pays every pending proof whose review deadline has
     * passed, as if the advertiser had approved it. Safe to run
     * repeatedly and concurrently: each submission is re-checked under
     * its lock and the settlement reference can only be posted once.
     */
    public function approveOverdue(?Carbon $now = null, int $limit = 500): int
    {
        $now ??= Carbon::now();
        $approved = 0;

        $ids = CampaignSubmission::query()
            ->where('status', SubmissionStatus::Pending->value)
            ->whereNotNull('review_due_at')
            ->where('review_due_at', '<=', $now)
            ->orderBy('review_due_at')
            ->limit($limit)
            ->pluck('id');

        foreach ($ids as $id) {
            $approved += DB::transaction(function () use ($id, $now): int {
                $submission = CampaignSubmission::query()->find($id);
                $campaign = $submission !== null ? Campaign::query()->whereKey($submission->campaign_id)->lockForUpdate()->first() : null;
                $locked = $campaign !== null ? CampaignSubmission::query()->whereKey($id)->lockForUpdate()->first() : null;

                if ($campaign === null
                    || $locked === null
                    || $locked->status !== SubmissionStatus::Pending
                    || $locked->review_due_at === null
                    || $locked->review_due_at->gt($now)
                ) {
                    return 0;
                }

                $this->approveLocked($campaign, $locked, null);

                return 1;
            });
        }

        return $approved;
    }

    /**
     * Rejects proofs that were sent back for changes and not resubmitted
     * in time, freeing their slots (and releasing their reward if the
     * campaign has already finished).
     */
    public function expireRevisions(?Carbon $now = null, int $limit = 500): int
    {
        $now ??= Carbon::now();
        $expired = 0;

        $ids = CampaignSubmission::query()
            ->where('status', SubmissionStatus::RevisionRequested->value)
            ->whereNotNull('revision_due_at')
            ->where('revision_due_at', '<=', $now)
            ->orderBy('revision_due_at')
            ->limit($limit)
            ->pluck('id');

        foreach ($ids as $id) {
            $expired += DB::transaction(function () use ($id, $now): int {
                $submission = CampaignSubmission::query()->find($id);
                $campaign = $submission !== null ? Campaign::query()->whereKey($submission->campaign_id)->lockForUpdate()->first() : null;
                $locked = $campaign !== null ? CampaignSubmission::query()->whereKey($id)->lockForUpdate()->first() : null;

                if ($campaign === null
                    || $locked === null
                    || $locked->status !== SubmissionStatus::RevisionRequested
                    || $locked->revision_due_at === null
                    || $locked->revision_due_at->gt($now)
                ) {
                    return 0;
                }

                $this->rejectLocked($campaign, $locked, null, 'No new proof was sent before the deadline.');

                return 1;
            });
        }

        return $expired;
    }

    /**
     * Approves or rejects many pending submissions, each in its own
     * transaction through approve() / reject(), so one that has moved on
     * or isn't the reviewer's to review doesn't stop the rest.
     *
     * @param  list<string>  $submissionIds
     * @return array{done: int, skipped: int}
     */
    public function reviewMany(User $reviewer, array $submissionIds, bool $approve, string $reason = ''): array
    {
        $done = 0;
        $skipped = 0;

        $submissions = CampaignSubmission::query()
            ->whereIn('id', array_values(array_unique($submissionIds)))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $skipped += count(array_unique($submissionIds)) - $submissions->count();

        foreach ($submissions as $submission) {
            try {
                $approve ? $this->approve($reviewer, $submission) : $this->reject($reviewer, $submission, $reason);
                $done++;
            } catch (CampaignException) {
                $skipped++;
            }
        }

        return ['done' => $done, 'skipped' => $skipped];
    }

    /**
     * Moves approved rewards whose hold period has ended from
     * earning_pending to earning_available, and pays the worker's
     * referrer their commission in the same transaction (see
     * ReferralCommissions). Safe to run repeatedly and concurrently: each
     * submission is re-checked under its row lock and each ledger
     * reference can only be posted once.
     */
    public function matureDue(?Carbon $now = null, int $limit = 500): int
    {
        $now ??= Carbon::now();
        $matured = 0;

        // Totals per user, so each worker and referrer gets one notice for
        // the whole run rather than one per task.
        /** @var array<int, array{atomic: int, tasks: int}> $rewards */
        $rewards = [];
        /** @var array<int, array{atomic: int, tasks: int}> $referrals */
        $referrals = [];

        $ids = CampaignSubmission::query()
            ->where('status', SubmissionStatus::Approved->value)
            ->whereNull('matured_at')
            ->where('available_at', '<=', $now)
            ->orderBy('available_at')
            ->limit($limit)
            ->pluck('id');

        foreach ($ids as $id) {
            $done = DB::transaction(function () use ($id, $now): ?array {
                $locked = CampaignSubmission::query()->whereKey($id)->lockForUpdate()->first();

                if ($locked === null
                    || $locked->status !== SubmissionStatus::Approved
                    || $locked->matured_at !== null
                    || $locked->available_at === null
                    || $locked->available_at->gt($now)
                ) {
                    return null;
                }

                $this->ledger->matureSubmission($locked);
                $commission = $this->referralCommissions->payForMaturedSubmission($locked);

                $locked->matured_at = $now;
                $locked->save();

                $referrerId = $commission !== null && $commission->isPositive()
                    ? Referral::query()->where('referred_id', $locked->worker_id)->value('referrer_id')
                    : null;

                return [
                    'worker' => $locked->worker_id,
                    'atomic' => $locked->worker_amount_atomic,
                    'referrer' => $referrerId !== null ? (int) $referrerId : null,
                    'commission' => $referrerId !== null ? $commission?->atomic() : null,
                ];
            });

            if ($done === null) {
                continue;
            }

            $matured++;

            $rewards[$done['worker']]['atomic'] = ($rewards[$done['worker']]['atomic'] ?? 0) + $done['atomic'];
            $rewards[$done['worker']]['tasks'] = ($rewards[$done['worker']]['tasks'] ?? 0) + 1;

            if ($done['referrer'] !== null && $done['commission'] !== null) {
                $referrals[$done['referrer']]['atomic'] = ($referrals[$done['referrer']]['atomic'] ?? 0) + $done['commission'];
                $referrals[$done['referrer']]['tasks'] = ($referrals[$done['referrer']]['tasks'] ?? 0) + 1;
            }
        }

        foreach ($rewards as $workerId => $total) {
            $this->notifier->rewardsAvailable($workerId, Money::fromAtomic($total['atomic'], Currency::USD), $total['tasks']);
        }

        foreach ($referrals as $referrerId => $total) {
            $this->notifier->referralEarnings($referrerId, Money::fromAtomic($total['atomic'], Currency::USD), $total['tasks']);
        }

        return $matured;
    }

    public static function reviewDays(): int
    {
        return self::clampReviewDays((int) config('campaigns.default_review_days', 3));
    }

    public static function clampReviewDays(int $days): int
    {
        $min = max(1, (int) config('campaigns.min_review_days', 1));
        $max = max($min, (int) config('campaigns.max_review_days', 14));

        return min($max, max($min, $days));
    }

    public static function revisionDays(): int
    {
        return max(1, (int) config('campaigns.revision_days', 3));
    }

    public function holdDaysFor(int $workerId, Carbon $now): int
    {
        $createdAt = User::query()->whereKey($workerId)->value('created_at');
        $accountAgeLimit = $now->copy()->subDays((int) config('campaigns.new_account_age_days', 30));

        $isNewAccount = $createdAt === null || Carbon::parse($createdAt)->gt($accountAgeLimit);

        return $isNewAccount
            ? (int) config('campaigns.new_account_hold_days', 14)
            : (int) config('campaigns.hold_days', 7);
    }

    public function canModerate(User $user): bool
    {
        return $user->can(self::PERMISSION_MODERATE) && ! $user->account_status->blocksProtectedRoutes();
    }

    /**
     * True when a worker from $countryCode may do this campaign. Empty
     * targeting means every country where earning is enabled.
     */
    public function targetsCountry(Campaign $campaign, ?string $countryCode): bool
    {
        if ($countryCode === null) {
            return false;
        }

        $targeted = $campaign->countries()->pluck('code')->all();

        return $targeted === [] || in_array(strtoupper($countryCode), $targeted, true);
    }

    /**
     * Approves a locked pending submission and pays it. $reviewer is null
     * when the review deadline approved it.
     */
    private function approveLocked(Campaign $campaign, CampaignSubmission $locked, ?User $reviewer): void
    {
        $now = Carbon::now();
        $locked->status = SubmissionStatus::Approved;
        $locked->reviewed_by = $reviewer?->id;
        $locked->reviewed_at = $now;
        $locked->auto_approved = $reviewer === null;
        $locked->review_due_at = null;
        $locked->available_at = $now->copy()->addDays($this->holdDaysFor($locked->worker_id, $now));
        $locked->save();

        $this->ledger->settleSubmission($campaign, $locked, $reviewer);

        $campaign->approved_count++;
        $campaign->save();

        if ($campaign->approved_count >= $campaign->slots && $campaign->status !== CampaignStatus::Finished) {
            $this->campaigns->finishLocked($campaign, $reviewer);
        }

        $this->notifier->submissionApproved($locked, $campaign);
    }

    /**
     * Rejects a locked pending (or sent-back) submission and frees its
     * slot. $reviewer is null when a missed revision deadline rejected it.
     */
    private function rejectLocked(Campaign $campaign, CampaignSubmission $locked, ?User $reviewer, string $reason): void
    {
        $locked->status = SubmissionStatus::Rejected;
        $locked->reviewed_by = $reviewer?->id;
        $locked->reviewed_at = Carbon::now();
        $locked->rejection_reason = $reason;
        $locked->review_due_at = null;
        $locked->revision_due_at = null;
        $locked->save();

        $campaign->slots_claimed = max(0, $campaign->slots_claimed - 1);
        $campaign->save();

        // While the campaign runs, the freed slot keeps its share of the
        // reservation for the next worker. Once it has finished, nobody
        // can take the slot, so its reward and fee go back to the
        // advertiser. Fees are only ever taken on approved tasks.
        if ($campaign->status === CampaignStatus::Finished) {
            $this->ledger->releaseRejectedReward($campaign, $locked, $reviewer);
        }

        $this->notifier->submissionRejected($locked, $campaign);
    }

    private static function reviewDueAt(Campaign $campaign): Carbon
    {
        return Carbon::now()->addDays(self::clampReviewDays($campaign->review_days ?: self::reviewDays()));
    }

    private static function imageDirectory(string $campaignId): string
    {
        return 'proof-images/'.$campaignId;
    }

    /**
     * @return array{0: Campaign, 1: CampaignSubmission}
     */
    private function lockForReview(CampaignSubmission $submission): array
    {
        $campaign = Campaign::query()->whereKey($submission->campaign_id)->lockForUpdate()->first();
        $locked = CampaignSubmission::query()->whereKey($submission->getKey())->lockForUpdate()->first();

        if ($campaign === null || $locked === null || $locked->status !== SubmissionStatus::Pending) {
            throw CampaignException::because(CampaignErrorCode::InvalidState);
        }

        return [$campaign, $locked];
    }

    /**
     * Returns true when the reviewer acts as staff, false when they act
     * as the campaign's advertiser.
     */
    private function authorizeReviewer(User $reviewer, Campaign $campaign, CampaignSubmission $submission): bool
    {
        if ($submission->worker_id === $reviewer->id) {
            throw CampaignException::because(CampaignErrorCode::OwnSubmission);
        }

        if ($campaign->advertiser_id === $reviewer->id) {
            return false;
        }

        if ($this->canModerate($reviewer)) {
            return true;
        }

        throw CampaignException::because(CampaignErrorCode::NotAllowed);
    }

    /**
     * @return array<string, string|int|null>
     */
    private function auditState(CampaignSubmission $submission): array
    {
        return [
            'status' => $submission->status->value,
            'campaign_id' => $submission->campaign_id,
            'worker_id' => $submission->worker_id,
            'reward_atomic' => (string) $submission->reward_atomic,
            'worker_amount_atomic' => (string) $submission->worker_amount_atomic,
            'platform_fee_atomic' => (string) $submission->platform_fee_atomic,
            'revision_count' => $submission->revision_count,
        ];
    }

    /**
     * @param  array<string, string|int|null>  $before
     */
    private function audit(User $staff, string $action, CampaignSubmission $submission, array $before, string $reason): void
    {
        AuditEvent::record(
            actor: $staff,
            action: $action,
            entityType: self::AUDIT_ENTITY_TYPE,
            entityId: null,
            before: $before,
            after: $this->auditState($submission),
            reason: $reason,
            entityKey: $submission->id,
        );
    }
}
