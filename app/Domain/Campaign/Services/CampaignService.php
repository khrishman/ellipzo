<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Services;

use App\Domain\Campaign\Data\CampaignInput;
use App\Domain\Campaign\Data\LiveCampaignChanges;
use App\Domain\Campaign\Enums\CampaignErrorCode;
use App\Domain\Campaign\Enums\CampaignStatus;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignTopUp;
use App\Domain\Notification\Services\Notifier;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only code that creates campaigns or changes their status.
 *
 * Every status change runs in one database transaction that locks the
 * campaign row first and re-reads its state under that lock, so two
 * staff members (or a staff member and the advertiser) can never both
 * act on the same campaign. Money moves only through CampaignLedger.
 *
 * Platform fee: the rate in config/campaigns.php is copied onto the
 * campaign each time it is saved as a draft and when it is sent for
 * review (see PlatformFeePolicy). After that it never changes, so a
 * campaign that is pending, active or finished keeps the fee it was
 * approved with.
 *
 * Funding: approving a campaign reserves its whole budget from the
 * advertiser's advertising_available balance, which advertisers fund with
 * staff-confirmed deposits (DepositService). Finance staff can still top
 * it up with the audited administrative adjustment.
 *
 * Live changes: once a campaign is running or paused its task (title,
 * steps, proof, link, reward) and fee stay as approved. The advertiser
 * can still add slots, move the end date, change countries and change
 * who may do it (changeLive). Added slots are funded straight away at the
 * campaign's own cost per task, so every slot in a campaign costs the
 * same and finishing it releases exactly what was reserved.
 */
final class CampaignService
{
    public const string PERMISSION_MODERATE = 'campaigns.moderate';

    private const string AUDIT_ENTITY_TYPE = 'campaign';

    public function __construct(
        private readonly CampaignEligibility $eligibility,
        private readonly CampaignLedger $ledger,
        private readonly PlatformFeePolicy $fees,
        private readonly Notifier $notifier,
    ) {}

    // ---------------------------------------------------------------
    // Advertiser actions
    // ---------------------------------------------------------------

    public function create(User $advertiser, CampaignInput $input): Campaign
    {
        $this->eligibility->assertCanAdvertise($advertiser);
        $this->assertValidInput($input);

        return DB::transaction(function () use ($advertiser, $input): Campaign {
            $campaign = new Campaign;
            $campaign->advertiser_id = $advertiser->id;
            $campaign->status = CampaignStatus::Draft;
            $this->fill($campaign, $input);
            $campaign->save();

            $campaign->countries()->sync($input->countryCodes);

            return $campaign;
        });
    }

    public function update(User $advertiser, Campaign $campaign, CampaignInput $input): Campaign
    {
        $this->eligibility->assertCanAdvertise($advertiser);
        $this->assertValidInput($input);

        return DB::transaction(function () use ($advertiser, $campaign, $input): Campaign {
            $locked = $this->lock($campaign);
            $this->assertOwner($advertiser, $locked);

            if ($locked->status !== CampaignStatus::Draft) {
                throw CampaignException::because(CampaignErrorCode::NotEditable);
            }

            $this->fill($locked, $input);
            $locked->save();
            $locked->countries()->sync($input->countryCodes);

            return $locked;
        });
    }

    /**
     * Changes a running or paused campaign. Added slots are charged now
     * from advertising_available at the campaign's cost per task (worker
     * reward + its fixed platform fee); if the balance doesn't cover them
     * nothing changes.
     */
    public function changeLive(User $advertiser, Campaign $campaign, LiveCampaignChanges $changes): Campaign
    {
        $this->eligibility->assertCanAdvertise($advertiser);

        if ($changes->addSlots < 0 || $changes->addSlots > (int) config('campaigns.max_top_up_slots', 10000)) {
            throw CampaignException::because(CampaignErrorCode::InvalidTopUp);
        }

        if ($changes->endsAt !== null && $changes->endsAt->lte(Carbon::now())) {
            throw CampaignException::because(CampaignErrorCode::InvalidSchedule);
        }

        $this->assertValidAudience($changes->minWorkerLevel);
        $this->assertValidCountries($changes->countryCodes);

        return DB::transaction(function () use ($advertiser, $campaign, $changes): Campaign {
            $locked = $this->lock($campaign);
            $this->assertOwner($advertiser, $locked);

            if (! $locked->isLive()) {
                throw CampaignException::because(CampaignErrorCode::NotLive);
            }

            if ($changes->endsAt !== null && $locked->starts_at !== null && $changes->endsAt->lte($locked->starts_at)) {
                throw CampaignException::because(CampaignErrorCode::InvalidSchedule);
            }

            $this->assertValidDailyLimit($changes->dailyLimit);

            if ($changes->addSlots > 0) {
                if ($locked->slots + $changes->addSlots > (int) config('campaigns.max_slots')) {
                    throw CampaignException::because(CampaignErrorCode::InvalidTopUp);
                }

                $costPerTask = $locked->costPerTask();
                $amount = $costPerTask->multiplyByInteger($changes->addSlots);

                $topUp = new CampaignTopUp;
                $topUp->campaign_id = $locked->id;
                $topUp->advertiser_id = $advertiser->id;
                $topUp->slots_added = $changes->addSlots;
                $topUp->cost_per_task_atomic = $costPerTask->atomic();
                $topUp->amount_atomic = $amount->atomic();
                $topUp->save();

                $this->ledger->reserveTopUp($locked, $topUp, $advertiser);

                $locked->slots += $changes->addSlots;
                $locked->budget_atomic += $amount->atomic();
            }

            $locked->ends_at = $changes->endsAt;
            $locked->worker_audience = $changes->workerAudience;
            $locked->min_worker_level = $changes->minWorkerLevel;
            $locked->daily_limit = $changes->dailyLimit;
            $locked->save();
            $locked->countries()->sync($changes->countryCodes);

            return $locked;
        });
    }

    /**
     * A new draft with the same task, reward, slots, countries and worker
     * rules, for running a campaign again. Dates are left empty.
     */
    public function duplicate(User $advertiser, Campaign $campaign): Campaign
    {
        $this->assertOwner($advertiser, $campaign);
        $campaign->loadMissing('countries:code');

        return $this->create($advertiser, new CampaignInput(
            title: $campaign->title,
            instructions: $campaign->instructions,
            proofInstructions: $campaign->proof_instructions,
            taskUrl: $campaign->task_url,
            reward: $campaign->reward(),
            slots: $campaign->slots,
            startsAt: null,
            endsAt: null,
            countryCodes: array_values(array_filter(
                $campaign->countries->pluck('code')->all(),
                fn (string $code): bool => $this->eligibility->isEarningCountry($code),
            )),
            workerAudience: $campaign->worker_audience,
            minWorkerLevel: min($campaign->min_worker_level, WorkerStats::maxLevel()),
            dailyLimit: $campaign->daily_limit !== null ? min($campaign->daily_limit, $campaign->slots) : null,
            reviewDays: SubmissionService::clampReviewDays($campaign->review_days),
            proofImagesRequired: min($campaign->proof_images_required, ProofImageStore::maxPerSubmission()),
        ));
    }

    public function submitForReview(User $advertiser, Campaign $campaign): Campaign
    {
        $this->eligibility->assertCanAdvertise($advertiser);

        return DB::transaction(function () use ($advertiser, $campaign): Campaign {
            $locked = $this->lock($campaign);
            $this->assertOwner($advertiser, $locked);
            $this->assertStatus($locked, CampaignStatus::Draft);

            if ($locked->hasEnded()) {
                throw CampaignException::because(CampaignErrorCode::InvalidSchedule);
            }

            // The fee is fixed here, at the rate in force when the
            // advertiser sends the campaign, and approval reserves exactly
            // the budget it shows.
            $locked->applyPlatformFee($this->fees->current());
            $locked->status = CampaignStatus::PendingReview;
            $locked->submitted_at = Carbon::now();
            $locked->save();

            $this->notifier->campaignSubmittedForReview($locked);

            return $locked;
        });
    }

    public function pause(User $advertiser, Campaign $campaign): Campaign
    {
        return DB::transaction(function () use ($advertiser, $campaign): Campaign {
            $locked = $this->lock($campaign);
            $this->assertOwner($advertiser, $locked);
            $this->assertStatus($locked, CampaignStatus::Active);

            $locked->status = CampaignStatus::Paused;
            $locked->save();

            return $locked;
        });
    }

    public function resume(User $advertiser, Campaign $campaign): Campaign
    {
        return DB::transaction(function () use ($advertiser, $campaign): Campaign {
            $locked = $this->lock($campaign);
            $this->assertOwner($advertiser, $locked);
            $this->assertStatus($locked, CampaignStatus::Paused);

            if ($locked->hasEnded()) {
                throw CampaignException::because(CampaignErrorCode::EndedCampaign);
            }

            $locked->status = CampaignStatus::Active;
            $locked->save();

            return $locked;
        });
    }

    public function finish(User $advertiser, Campaign $campaign): Campaign
    {
        return DB::transaction(function () use ($advertiser, $campaign): Campaign {
            $locked = $this->lock($campaign);
            $this->assertOwner($advertiser, $locked);

            if (! in_array($locked->status, [CampaignStatus::Active, CampaignStatus::Paused], true)) {
                throw CampaignException::because(CampaignErrorCode::InvalidState);
            }

            // They pressed Finish themselves, so they don't need telling.
            $this->finishLocked($locked, $advertiser, notifyAdvertiser: false);

            return $locked;
        });
    }

    // ---------------------------------------------------------------
    // Staff actions
    // ---------------------------------------------------------------

    public function approve(User $staff, Campaign $campaign): Campaign
    {
        $this->assertModerator($staff);

        return DB::transaction(function () use ($staff, $campaign): Campaign {
            $locked = $this->lock($campaign);

            if ($locked->advertiser_id === $staff->id) {
                throw CampaignException::because(CampaignErrorCode::NotAllowed);
            }

            $this->assertStatus($locked, CampaignStatus::PendingReview);

            if ($locked->hasEnded()) {
                throw CampaignException::because(CampaignErrorCode::EndedCampaign);
            }

            $before = $this->auditState($locked);

            $this->ledger->reserveBudget($locked, $staff);

            $now = Carbon::now();
            $locked->status = CampaignStatus::Active;
            $locked->reviewed_by = $staff->id;
            $locked->reviewed_at = $now;
            $locked->activated_at = $now;
            $locked->review_note = null;
            $locked->save();

            AuditEvent::record(
                actor: $staff,
                action: 'campaign.approved',
                entityType: self::AUDIT_ENTITY_TYPE,
                entityId: null,
                before: $before,
                after: $this->auditState($locked),
                reason: 'Campaign approved and budget reserved.',
                entityKey: $locked->id,
            );

            $this->notifier->campaignApproved($locked);

            return $locked;
        });
    }

    public function reject(User $staff, Campaign $campaign, string $note): Campaign
    {
        $this->assertModerator($staff);
        $note = trim($note);

        return DB::transaction(function () use ($staff, $campaign, $note): Campaign {
            $locked = $this->lock($campaign);

            if ($locked->advertiser_id === $staff->id) {
                throw CampaignException::because(CampaignErrorCode::NotAllowed);
            }

            $this->assertStatus($locked, CampaignStatus::PendingReview);

            $before = $this->auditState($locked);

            $locked->status = CampaignStatus::Draft;
            $locked->review_note = $note;
            $locked->reviewed_by = $staff->id;
            $locked->reviewed_at = Carbon::now();
            $locked->save();

            // A campaign can be sent back more than once, and audit rows
            // are unique per (entity_type, entity_key, action).
            AuditEvent::record(
                actor: $staff,
                action: 'campaign.returned',
                entityType: self::AUDIT_ENTITY_TYPE,
                entityId: null,
                before: $before,
                after: $this->auditState($locked),
                reason: $note,
                entityKey: $locked->id.':'.strtolower((string) Str::ulid()),
            );

            $this->notifier->campaignReturned($locked);

            return $locked;
        });
    }

    // ---------------------------------------------------------------
    // System actions
    // ---------------------------------------------------------------

    /**
     * Finishes active or paused campaigns whose end date has passed and
     * releases their unclaimed budget. Returns how many were finished.
     */
    public function finishEnded(?Carbon $now = null): int
    {
        $now ??= Carbon::now();
        $finished = 0;

        $ids = Campaign::query()
            ->whereIn('status', [CampaignStatus::Active->value, CampaignStatus::Paused->value])
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', $now)
            ->orderBy('ends_at')
            ->limit(500)
            ->pluck('id');

        foreach ($ids as $id) {
            $finished += DB::transaction(function () use ($id, $now): int {
                $locked = Campaign::query()->whereKey($id)->lockForUpdate()->first();

                if ($locked === null
                    || ! in_array($locked->status, [CampaignStatus::Active, CampaignStatus::Paused], true)
                    || ! $locked->hasEnded($now)
                ) {
                    return 0;
                }

                $this->finishLocked($locked, null);

                return 1;
            });
        }

        return $finished;
    }

    /**
     * Marks a locked, funded campaign finished and releases the budget of
     * every slot nobody has claimed. Rewards for submissions still
     * pending stay reserved until they're reviewed.
     */
    public function finishLocked(Campaign $locked, ?User $actor, bool $notifyAdvertiser = true): void
    {
        $unclaimedSlots = max(0, $locked->slots - $locked->slots_claimed);

        $this->ledger->releaseUnusedBudget($locked, $locked->costPerTask()->multiplyByInteger($unclaimedSlots), $actor);

        $locked->status = CampaignStatus::Finished;
        $locked->finished_at = Carbon::now();
        $locked->save();

        if ($notifyAdvertiser) {
            $this->notifier->campaignFinished($locked);
        }
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    public function canModerate(User $user): bool
    {
        return $user->can(self::PERMISSION_MODERATE) && ! $user->account_status->blocksProtectedRoutes();
    }

    private function assertModerator(User $staff): void
    {
        if (! $this->canModerate($staff)) {
            throw CampaignException::because(CampaignErrorCode::NotAllowed);
        }
    }

    private function lock(Campaign $campaign): Campaign
    {
        $locked = Campaign::query()->whereKey($campaign->getKey())->lockForUpdate()->first();

        if ($locked === null) {
            throw CampaignException::because(CampaignErrorCode::InvalidState);
        }

        return $locked;
    }

    private function assertOwner(User $advertiser, Campaign $campaign): void
    {
        if ($campaign->advertiser_id !== $advertiser->id) {
            throw CampaignException::because(CampaignErrorCode::NotAllowed);
        }
    }

    private function assertStatus(Campaign $campaign, CampaignStatus $expected): void
    {
        if ($campaign->status !== $expected) {
            throw CampaignException::because(CampaignErrorCode::InvalidState);
        }
    }

    private function assertValidInput(CampaignInput $input): void
    {
        $min = Money::fromDecimalString((string) config('campaigns.min_reward'), Currency::USD);
        $max = Money::fromDecimalString((string) config('campaigns.max_reward'), Currency::USD);

        if ($input->reward->isLessThan($min) || $input->reward->isGreaterThan($max)) {
            throw CampaignException::because(CampaignErrorCode::InvalidReward);
        }

        if ($input->slots < 1 || $input->slots > (int) config('campaigns.max_slots')) {
            throw CampaignException::because(CampaignErrorCode::InvalidSlots);
        }

        if ($input->endsAt !== null) {
            if ($input->endsAt->lte(Carbon::now())) {
                throw CampaignException::because(CampaignErrorCode::InvalidSchedule);
            }

            if ($input->startsAt !== null && $input->endsAt->lte($input->startsAt)) {
                throw CampaignException::because(CampaignErrorCode::InvalidSchedule);
            }
        }

        if ($input->reviewDays !== null && SubmissionService::clampReviewDays($input->reviewDays) !== $input->reviewDays) {
            throw CampaignException::because(CampaignErrorCode::InvalidReviewDays);
        }

        if ($input->proofImagesRequired < 0 || $input->proofImagesRequired > ProofImageStore::maxPerSubmission()) {
            throw CampaignException::because(CampaignErrorCode::InvalidProofImageCount);
        }

        $this->assertValidCountries($input->countryCodes);
        $this->assertValidAudience($input->minWorkerLevel);
        $this->assertValidDailyLimit($input->dailyLimit);
    }

    private function assertValidDailyLimit(?int $dailyLimit): void
    {
        if ($dailyLimit !== null && ($dailyLimit < 1 || $dailyLimit > (int) config('campaigns.max_slots'))) {
            throw CampaignException::because(CampaignErrorCode::InvalidDailyLimit);
        }
    }

    /**
     * @param  list<string>  $countryCodes
     */
    private function assertValidCountries(array $countryCodes): void
    {
        foreach ($countryCodes as $code) {
            if (! $this->eligibility->isEarningCountry($code)) {
                throw CampaignException::because(CampaignErrorCode::InvalidCountry);
            }
        }
    }

    private function assertValidAudience(int $minWorkerLevel): void
    {
        if ($minWorkerLevel < 0 || $minWorkerLevel > WorkerStats::maxLevel()) {
            throw CampaignException::because(CampaignErrorCode::InvalidWorkerLevel);
        }
    }

    private function fill(Campaign $campaign, CampaignInput $input): void
    {
        $campaign->title = $input->title;
        $campaign->instructions = $input->instructions;
        $campaign->proof_instructions = $input->proofInstructions;
        $campaign->task_url = $input->taskUrl;
        $campaign->review_days = $input->reviewDays ?? SubmissionService::reviewDays();
        $campaign->proof_images_required = $input->proofImagesRequired;
        $campaign->reward_atomic = $input->reward->atomic();
        $campaign->slots = $input->slots;
        $campaign->starts_at = $input->startsAt;
        $campaign->ends_at = $input->endsAt;
        $campaign->worker_audience = $input->workerAudience;
        $campaign->min_worker_level = $input->minWorkerLevel;
        $campaign->daily_limit = $input->dailyLimit;
        $campaign->applyPlatformFee($this->fees->current());
    }

    /**
     * @return array<string, string|int|null>
     */
    private function auditState(Campaign $campaign): array
    {
        return [
            'status' => $campaign->status->value,
            'advertiser_id' => $campaign->advertiser_id,
            'reward_atomic' => (string) $campaign->reward_atomic,
            'platform_fee_bps' => $campaign->platform_fee_bps,
            'platform_fee_mode' => $campaign->platform_fee_mode?->value,
            'platform_fee_atomic' => (string) $campaign->platform_fee_atomic,
            'slots' => $campaign->slots,
            'budget_atomic' => (string) $campaign->budget_atomic,
        ];
    }
}
