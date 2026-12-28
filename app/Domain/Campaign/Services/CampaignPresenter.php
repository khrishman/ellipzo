<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Services;

use App\Domain\Campaign\Enums\CampaignStatus;
use App\Domain\Campaign\Enums\PlatformFeeMode;
use App\Domain\Campaign\Enums\SubmissionStatus;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Shared\Money\Money;
use Illuminate\Support\Carbon;

/**
 * Shapes campaign and submission data for pages. Workers only ever see
 * what they will be credited (reward minus any fee taken from it), never
 * the advertiser's cost. Only allowlisted fields
 * leave here, never raw models. Advertisers see a worker's username, not
 * their name or email; staff see name and email.
 */
final class CampaignPresenter
{
    /**
     * @return array{atomic: string, formatted: string, currency: string}
     */
    public static function money(Money $money): array
    {
        $decimal = $money->toDecimalString();
        [$whole, $fraction] = explode('.', $decimal);
        $fraction = rtrim($fraction, '0');

        return [
            'atomic' => $money->atomicString(),
            'formatted' => $whole.'.'.str_pad($fraction, 2, '0'),
            'currency' => $money->currency()->value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function campaignSummary(Campaign $campaign): array
    {
        return [
            'id' => $campaign->id,
            'title' => $campaign->title,
            'status' => $campaign->status->value,
            'statusLabel' => $campaign->status->label(),
            'reward' => self::money($campaign->reward()),
            'workerReward' => self::money($campaign->workerReward()),
            'platformFee' => self::money($campaign->platformFee()),
            'platformFeePercent' => $campaign->platformFeeTerms()->percent(),
            'platformFeeMode' => ($campaign->platform_fee_mode ?? PlatformFeeMode::OnTop)->value,
            'costPerTask' => self::money($campaign->costPerTask()),
            'budget' => self::money($campaign->budget()),
            'spent' => self::money($campaign->spent()),
            'slots' => $campaign->slots,
            'slotsClaimed' => $campaign->slots_claimed,
            'approvedCount' => $campaign->approved_count,
            'pendingCount' => (int) ($campaign->pending_submissions_count ?? 0),
            'startsAt' => self::date($campaign->starts_at),
            'endsAt' => self::date($campaign->ends_at),
            'createdAt' => self::date($campaign->created_at),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function campaignDetail(Campaign $campaign): array
    {
        $campaign->loadMissing('countries:code,name');

        return [
            ...$this->campaignSummary($campaign),
            'instructions' => $campaign->instructions,
            'proofInstructions' => $campaign->proof_instructions,
            'taskUrl' => $campaign->task_url,
            'countries' => $campaign->countries->map(fn ($country): array => ['code' => $country->code, 'name' => $country->name])->values()->all(),
            'reviewNote' => $campaign->review_note,
            'submittedAt' => self::date($campaign->submitted_at),
            'activatedAt' => self::date($campaign->activated_at),
            'finishedAt' => self::date($campaign->finished_at),
        ];
    }

    /**
     * What the owner may do next. Display only: CampaignService decides.
     *
     * @return array<string, bool>
     */
    public function ownerActions(Campaign $campaign): array
    {
        return [
            'canEdit' => $campaign->status === CampaignStatus::Draft,
            'canSubmit' => $campaign->status === CampaignStatus::Draft,
            'canPause' => $campaign->status === CampaignStatus::Active,
            'canResume' => $campaign->status === CampaignStatus::Paused && ! $campaign->hasEnded(),
            'canFinish' => in_array($campaign->status, [CampaignStatus::Active, CampaignStatus::Paused], true),
        ];
    }

    /**
     * Form values for editing a draft.
     *
     * @return array<string, mixed>
     */
    public function formValues(Campaign $campaign): array
    {
        $campaign->loadMissing('countries:code');

        return [
            'title' => $campaign->title,
            'instructions' => $campaign->instructions,
            'proof_instructions' => $campaign->proof_instructions,
            'task_url' => $campaign->task_url ?? '',
            'reward' => self::money($campaign->reward())['formatted'],
            'slots' => (string) $campaign->slots,
            'starts_at' => self::date($campaign->starts_at) ?? '',
            'ends_at' => self::date($campaign->ends_at) ?? '',
            'countries' => $campaign->countries->pluck('code')->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function task(Campaign $campaign, bool $withInstructions = false): array
    {
        $item = [
            'id' => $campaign->id,
            'title' => $campaign->title,
            'reward' => self::money($campaign->workerReward()),
            'slotsLeft' => $campaign->slotsLeft(),
            'endsAt' => self::date($campaign->ends_at),
        ];

        if ($withInstructions) {
            $item['instructions'] = $campaign->instructions;
            $item['proofInstructions'] = $campaign->proof_instructions;
            $item['taskUrl'] = $campaign->task_url;
        }

        return $item;
    }

    /**
     * A worker's view of their own submission.
     *
     * @return array<string, mixed>
     */
    public function workerSubmission(CampaignSubmission $submission): array
    {
        return [
            'id' => $submission->id,
            'campaignTitle' => $submission->campaign?->title ?? '',
            'status' => $submission->status->value,
            'statusLabel' => $submission->status->label(),
            'reward' => self::money($submission->workerAmount()),
            'submittedAt' => self::date($submission->created_at),
            'reviewedAt' => self::date($submission->reviewed_at),
            'availableAt' => self::date($submission->available_at),
            'isAvailable' => $submission->matured_at !== null,
            'rejectionReason' => $submission->rejection_reason,
        ];
    }

    /**
     * A reviewer's view. $asStaff adds the worker's name and email.
     *
     * @return array<string, mixed>
     */
    public function reviewSubmission(CampaignSubmission $submission, bool $asStaff): array
    {
        $worker = $submission->worker;

        return [
            'id' => $submission->id,
            'campaignId' => $submission->campaign_id,
            'campaignTitle' => $submission->campaign?->title ?? '',
            'status' => $submission->status->value,
            'statusLabel' => $submission->status->label(),
            'reward' => self::money($submission->workerAmount()),
            'platformFee' => self::money($submission->platformFee()),
            'proofText' => $submission->proof_text,
            'proofUrl' => $submission->proof_url,
            'worker' => [
                'username' => $worker?->profile?->username,
                'name' => $asStaff ? $worker?->name : null,
                'email' => $asStaff ? $worker?->email : null,
            ],
            'submittedAt' => self::date($submission->created_at),
            'reviewedAt' => self::date($submission->reviewed_at),
            'rejectionReason' => $submission->rejection_reason,
            'canReview' => $submission->status === SubmissionStatus::Pending,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        $options = [];

        foreach (CampaignStatus::cases() as $status) {
            $options[$status->value] = $status->label();
        }

        return $options;
    }

    public static function date(?Carbon $value): ?string
    {
        return $value?->toIso8601String();
    }
}
