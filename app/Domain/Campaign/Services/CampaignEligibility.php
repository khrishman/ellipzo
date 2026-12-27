<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Services;

use App\Domain\Campaign\Enums\CampaignErrorCode;
use App\Domain\Campaign\Exceptions\CampaignException;
use App\Enums\EligibilityStatus;
use App\Models\User;
use App\Support\CountryCapabilityResolver;
use App\Support\EligibilityAssessor;

/**
 * Who may advertise and who may do tasks. Both need a fully eligible
 * account (active, verified email, complete profile, consents, country
 * open for registration and old enough) plus their country's
 * advertising_enabled or earning_enabled capability.
 */
final class CampaignEligibility
{
    public function __construct(
        private readonly EligibilityAssessor $eligibility,
        private readonly CountryCapabilityResolver $countries,
    ) {}

    public function advertiserProblem(User $user): ?CampaignErrorCode
    {
        if ($this->eligibility->assess($user)->status !== EligibilityStatus::Eligible) {
            return CampaignErrorCode::AdvertisingUnavailable;
        }

        if (! $this->countries->resolve($user->profile?->country_code)->advertisingEnabled) {
            return CampaignErrorCode::AdvertisingUnavailable;
        }

        return null;
    }

    public function workerProblem(User $user): ?CampaignErrorCode
    {
        if ($this->eligibility->assess($user)->status !== EligibilityStatus::Eligible) {
            return CampaignErrorCode::EarningUnavailable;
        }

        if (! $this->countries->resolve($user->profile?->country_code)->earningEnabled) {
            return CampaignErrorCode::EarningUnavailable;
        }

        return null;
    }

    public function assertCanAdvertise(User $user): void
    {
        $problem = $this->advertiserProblem($user);

        if ($problem !== null) {
            throw CampaignException::because($problem);
        }
    }

    public function assertCanWork(User $user): void
    {
        $problem = $this->workerProblem($user);

        if ($problem !== null) {
            throw CampaignException::because($problem);
        }
    }

    public function isEarningCountry(string $countryCode): bool
    {
        return $this->countries->resolve($countryCode)->earningEnabled;
    }
}
