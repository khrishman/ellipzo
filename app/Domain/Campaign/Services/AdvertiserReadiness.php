<?php

declare(strict_types=1);

namespace App\Domain\Campaign\Services;

use App\Domain\Wallet\Services\DepositMethodRegistry;
use App\Enums\EligibilityRequirement;
use App\Models\Country;
use App\Models\User;
use App\Support\CountryCapabilityResolver;
use App\Support\EligibilityAssessor;
use App\Support\MissingRequirement;

/**
 * The checklist an advertiser sees on the advertising overview: what has
 * to be in place before they can create a campaign and add funds, with
 * the page that fixes each step.
 *
 * It only explains the rules that CampaignEligibility and DepositService
 * already enforce; it never decides access itself. Steps that only staff
 * can change (a country not open yet) say so instead of linking anywhere.
 *
 * On a local install (APP_ENV=local) a step that comes from setup rather
 * than from the account also carries a localHint naming the command or
 * .env value that fixes it, so a fresh developer setup isn't a dead end.
 */
final class AdvertiserReadiness
{
    public function __construct(
        private readonly EligibilityAssessor $eligibility,
        private readonly CountryCapabilityResolver $countries,
        private readonly DepositMethodRegistry $depositMethods,
    ) {}

    /**
     * @return array{
     *     canAdvertise: bool,
     *     canAddFunds: bool,
     *     steps: list<array{key: string, label: string, done: bool, hint: string|null, href: string|null, localHint: string|null}>
     * }
     */
    public function for(User $user): array
    {
        $missing = array_map(
            fn (MissingRequirement $requirement): EligibilityRequirement => $requirement->code,
            $this->eligibility->assess($user)->missingRequirements,
        );
        $has = fn (EligibilityRequirement $code): bool => in_array($code, $missing, true);

        $countryCode = $user->profile?->country_code;
        $countryName = $countryCode !== null ? (Country::query()->where('code', $countryCode)->value('name') ?? $countryCode) : null;
        $capabilities = $this->countries->resolve($countryCode);
        $local = app()->environment('local');
        $enableCommand = $countryCode !== null ? "php artisan country:enable {$countryCode}" : null;

        $profileDone = ! $has(EligibilityRequirement::ProfileDateOfBirthMissing) && ! $has(EligibilityRequirement::ProfileCountryMissing);
        $termsDone = ! $has(EligibilityRequirement::LegalConsentRequired);
        $countryOpen = $countryCode !== null && ! $has(EligibilityRequirement::CountryNotEnabled);
        $ageDone = ! $has(EligibilityRequirement::CountryBelowMinimumAge);
        $advertisingOpen = $countryCode !== null && $capabilities->advertisingEnabled;
        $hasMethods = $countryCode !== null && $this->depositMethods->available($countryCode) !== [];
        $fundsOpen = $advertisingOpen && $capabilities->depositsEnabled && $hasMethods;

        $steps = [
            [
                'key' => 'profile',
                'label' => 'Add your date of birth and country',
                'done' => $profileDone,
                'hint' => $profileDone ? null : 'We need both to check that Ellipzo is open where you live.',
                'href' => $profileDone ? null : '/settings/profile',
                'localHint' => null,
            ],
            [
                'key' => 'terms',
                'label' => 'Accept the terms of service and privacy policy',
                'done' => $termsDone,
                'hint' => $termsDone ? null : 'Ellipzo has published new versions you haven\'t accepted yet.',
                'href' => $termsDone ? null : '/legal-acceptance',
                'localHint' => null,
            ],
            [
                'key' => 'country',
                'label' => $countryName !== null ? "Ellipzo is open in {$countryName}" : 'Ellipzo is open in your country',
                'done' => $countryOpen,
                'hint' => $countryOpen || $countryCode === null ? null : "Ellipzo isn't open in {$countryName} yet.",
                'href' => null,
                'localHint' => ! $countryOpen && $local && $enableCommand !== null ? "Run {$enableCommand} to open it on this computer." : null,
            ],
            [
                'key' => 'age',
                'label' => 'You meet the minimum age',
                'done' => $ageDone,
                'hint' => $ageDone ? null : "You need to be at least {$capabilities->minimumAge} to use Ellipzo in {$countryName}.",
                'href' => null,
                'localHint' => null,
            ],
            [
                'key' => 'advertising',
                'label' => $countryName !== null ? "Advertising is open in {$countryName}" : 'Advertising is open in your country',
                'done' => $advertisingOpen,
                'hint' => $advertisingOpen || $countryCode === null ? null : "Advertising isn't open in {$countryName} yet.",
                'href' => null,
                'localHint' => ! $advertisingOpen && $local && $enableCommand !== null ? "Run {$enableCommand} to open it on this computer." : null,
            ],
            [
                'key' => 'funds',
                'label' => 'Adding funds is set up',
                'done' => $fundsOpen,
                'hint' => $fundsOpen || $countryCode === null ? null : "Adding funds isn't available in {$countryName} yet.",
                'href' => null,
                'localHint' => $fundsOpen || ! $local || $countryCode === null ? null : $this->fundsLocalHint($capabilities->depositsEnabled && $advertisingOpen, $hasMethods, (string) $enableCommand),
            ],
        ];

        // The age step only means something once a country and birth date
        // are known; until then the profile step covers it.
        $steps = array_values(array_filter($steps, fn (array $step): bool => $step['key'] !== 'age' || ! $step['done'] || $profileDone));

        $accountReady = $profileDone && $termsDone && $countryOpen && $ageDone && ! $has(EligibilityRequirement::EmailNotVerified)
            && ! $has(EligibilityRequirement::AccountNotActive);

        return [
            'canAdvertise' => $accountReady && $advertisingOpen,
            'canAddFunds' => $accountReady && $fundsOpen,
            'steps' => $steps,
        ];
    }

    private function fundsLocalHint(bool $countryAllows, bool $hasMethods, string $enableCommand): string
    {
        if (! $countryAllows) {
            return "Run {$enableCommand} to open deposits on this computer.";
        }

        return $hasMethods
            ? 'Check the deposit settings in your .env file.'
            : 'Set DEPOSIT_ESEWA_ACCOUNT (or DEPOSIT_KHALTI_ACCOUNT, or a crypto address) in your .env file, then run php artisan config:clear.';
    }
}
