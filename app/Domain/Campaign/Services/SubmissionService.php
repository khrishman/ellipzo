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
        private readonly WorkerListService $workerLists,
    ) {}

    public function submit(User $worker, Campaign $campaign, string $proofText, ?string $proofUrl): CampaignSubmission
    {
        $this->eligibility->assertCanWork($worker);

        $countryCode = $worker->profile?->country_code;

        try {
            return DB::transaction(function () use ($worker, $campaign, $proofText, $proofUrl, $countryCode): CampaignSubmission {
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
                $submission->save();

                $locked->slots_claimed++;
                $locked->save();

                $this->notifier->submissionReceived($locked);

                return $submission;
            });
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

            $now = Carbon::now();
            $locked->status = SubmissionStatus::Approved;
            $locked->reviewed_by = $reviewer->id;
            $locked->reviewed_at = $now;
            $locked->available_at = $now->copy()->addDays($this->holdDaysFor($locked->worker_id, $now));
            $locked->save();

            $this->ledger->settleSubmission($campaign, $locked, $reviewer);

            $campaign->approved_count++;
            $campaign->save();

            if ($campaign->approved_count >= $campaign->slots && $campaign->status !== CampaignStatus::Finished) {
                $this->campaigns->finishLocked($campaign, $reviewer);
            }

            if ($asStaff) {
                $this->audit($reviewer, 'submission.approved', $locked, $before, 'Submission approved by staff.');
            }

            $this->notifier->submissionApproved($locked, $campaign);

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

            $locked->status = SubmissionStatus::Rejected;
            $locked->reviewed_by = $reviewer->id;
            $locked->reviewed_at = Carbon::now();
            $locked->rejection_reason = $reason;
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

            if ($asStaff) {
                $this->audit($reviewer, 'submission.rejected', $locked, $before, $reason);
            }

            $this->notifier->submissionRejected($locked, $campaign);

            return $locked;
        });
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
