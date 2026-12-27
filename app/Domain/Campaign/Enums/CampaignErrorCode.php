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
        };
    }
}
