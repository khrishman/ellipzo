<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Services;

use App\Domain\Campaign\Data\CampaignInput;
use App\Domain\Campaign\Enums\CampaignErrorCode;
use App\Domain\Campaign\Enums\CampaignStatus;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Domain\Campaign\Models\Campaign;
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

        foreach ($input->countryCodes as $code) {
            if (! $this->eligibility->isEarningCountry($code)) {
                throw CampaignException::because(CampaignErrorCode::InvalidCountry);
            }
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
