<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Enums;

/**
 * Every reason a campaign or submission action can be refused, with the
 * message shown to the person who tried it. Messages never include
 * balances or anything about other users.
 */
enum CampaignErrorCode: string
{
    case NotAllowed = 'not_allowed';
    case AdvertisingUnavailable = 'advertising_unavailable';
    case EarningUnavailable = 'earning_unavailable';
    case InvalidState = 'invalid_state';
    case NotEditable = 'not_editable';
    case InvalidReward = 'invalid_reward';
    case InvalidSlots = 'invalid_slots';
    case InvalidSchedule = 'invalid_schedule';
    case InvalidCountry = 'invalid_country';
    case InsufficientAdvertiserBalance = 'insufficient_advertiser_balance';
    case OwnCampaign = 'own_campaign';
    case NotOpen = 'not_open';
    case CountryNotTargeted = 'country_not_targeted';
    case NoSlotsLeft = 'no_slots_left';
    case AlreadySubmitted = 'already_submitted';
    case OwnSubmission = 'own_submission';
    case EndedCampaign = 'ended_campaign';
    case RevisionUsed = 'revision_used';
    case RevisionExpired = 'revision_expired';
    case ProofImagesRequired = 'proof_images_required';
    case TooManyProofImages = 'too_many_proof_images';
    case InvalidProofImage = 'invalid_proof_image';
    case InvalidReviewDays = 'invalid_review_days';
    case InvalidProofImageCount = 'invalid_proof_image_count';
    case NotLive = 'not_live';
    case InvalidTopUp = 'invalid_top_up';
    case InvalidWorkerLevel = 'invalid_worker_level';
    case WorkerNotAllowed = 'worker_not_allowed';
    case WorkerLevelTooLow = 'worker_level_too_low';
    case WorkerListFull = 'worker_list_full';
    case TopUpNotCovered = 'top_up_not_covered';
    case InvalidDailyLimit = 'invalid_daily_limit';
    case DailyLimitReached = 'daily_limit_reached';

    public function message(): string
    {
        return match ($this) {
            self::NotAllowed => 'You are not allowed to do that.',
            self::AdvertisingUnavailable => 'Creating campaigns is not available for your account yet.',
            self::EarningUnavailable => 'Tasks are not available for your account yet.',
            self::InvalidState => 'This campaign or submission has already moved on. Refresh the page to see where it stands.',
            self::NotEditable => 'Only draft campaigns can be changed.',
            self::InvalidReward => 'The reward per task is outside the allowed range.',
            self::InvalidSlots => 'The number of slots is outside the allowed range.',
            self::InvalidSchedule => 'The end date must be after the start date and in the future.',
            self::InvalidCountry => 'One of the chosen countries is not open for tasks.',
            self::InsufficientAdvertiserBalance => 'The advertiser does not have enough advertising balance to fund this campaign.',
            self::OwnCampaign => 'You cannot do tasks from your own campaign.',
            self::NotOpen => 'This task is not open right now.',
            self::CountryNotTargeted => 'This task is not available in your country.',
            self::NoSlotsLeft => 'All slots for this task are taken.',
            self::AlreadySubmitted => 'You have already submitted proof for this task.',
            self::OwnSubmission => 'You cannot review your own submission.',
            self::EndedCampaign => 'This campaign has ended.',
            self::RevisionUsed => 'This proof has already been sent back once. Approve or reject it now.',
            self::RevisionExpired => 'The time to send new proof for this task has passed.',
            self::ProofImagesRequired => 'This task needs more screenshots. Add the number the advertiser asked for.',
            self::TooManyProofImages => 'Too many screenshots. Remove some and try again.',
            self::InvalidProofImage => 'Screenshots must be JPEG, PNG or WebP images within the size limit.',
            self::InvalidReviewDays => 'The review time is outside the allowed range.',
            self::InvalidProofImageCount => 'The number of required screenshots is outside the allowed range.',
            self::NotLive => 'Only a running or paused campaign can be changed this way.',
            self::InvalidTopUp => 'The number of slots to add is outside the allowed range.',
            self::InvalidWorkerLevel => 'Pick one of the worker levels shown.',
            self::WorkerNotAllowed => 'This task is not available to you.',
            self::WorkerLevelTooLow => 'This task is for workers at a higher level. Your level goes up as more of your tasks are approved.',
            self::WorkerListFull => 'Your worker list is full. Remove someone before adding more.',
            self::InvalidDailyLimit => 'The daily limit must be between 1 and the number of slots.',
            self::DailyLimitReached => 'This task has had all the submissions it takes today. Try again tomorrow.',
            self::TopUpNotCovered => 'Your advertising balance does not cover the extra slots. Add funds first, or add fewer slots.',
        };
    }
}
