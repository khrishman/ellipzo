<?php

declare(strict_types=1);

namespace Tests\Feature\Campaign\Concerns;

use App\Domain\Campaign\Data\CampaignInput;
use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Services\CampaignService;
use App\Domain\Campaign\Services\SubmissionService;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Models\WalletAccount;
use App\Domain\Wallet\Services\LedgerBalanceReader;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Models\Country;
use App\Models\CountryCapability;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Carbon;

/**
 * Shared builders for campaign tests. Advertiser balances are funded
 * through BuildsAdministrativeAdjustmentFixtures::fundAccount(), a real
 * ledger posting - never a direct balance write.
 */
trait BuildsCampaignFixtures
{
    protected function openCountry(string $code = 'NP', bool $earning = true, bool $advertising = true): void
    {
        Country::query()->firstOrCreate(['code' => $code], ['name' => 'Test Country '.$code]);

        CountryCapability::query()->updateOrCreate(['country_code' => $code], [
            'registration_enabled' => true,
            'earning_enabled' => $earning,
            'advertising_enabled' => $advertising,
            'deposits_enabled' => false,
            'withdrawals_enabled' => false,
            'minimum_age' => 18,
        ]);
    }

    protected function eligibleUser(string $country = 'NP', ?int $accountAgeDays = 60): User
    {
        $this->openCountry($country);

        $user = User::factory()->create();

        if ($accountAgeDays !== null) {
            $user->forceFill(['created_at' => now()->subDays($accountAgeDays)])->save();
        }

        $user->profile()->create(['date_of_birth' => now()->subYears(25)->toDateString(), 'country_code' => $country]);

        return $user->fresh();
    }

    protected function fundedAdvertiser(int $advertisingAtomic = 100_000_000, string $country = 'NP'): User
    {
        $advertiser = $this->eligibleUser($country);
        $accounts = (new WalletAccountProvisioner)->provisionUserAccounts($advertiser);

        if ($advertisingAtomic > 0) {
            $this->fundAccount($accounts->advertisingAvailable, $advertisingAtomic);
        }

        return $advertiser;
    }

    protected function moderator(string $role = 'moderator'): User
    {
        (new RolePermissionSeeder)->run();

        $staff = User::factory()->create();
        $staff->assignRole($role);

        return $staff;
    }

    /**
     * @param  list<string>  $countries
     */
    protected function campaignInput(
        string $reward = '0.50',
        int $slots = 10,
        array $countries = [],
        string $title = 'Follow our page',
        ?Carbon $startsAt = null,
        ?Carbon $endsAt = null,
        ?int $reviewDays = null,
        int $proofImagesRequired = 0,
    ): CampaignInput {
        return new CampaignInput(
            title: $title,
            instructions: 'Open the page and follow it.',
            proofInstructions: 'Send your username.',
            taskUrl: 'https://example.com/page',
            reward: Money::fromDecimalString($reward, Currency::USD),
            slots: $slots,
            startsAt: $startsAt,
            endsAt: $endsAt,
            countryCodes: $countries,
            reviewDays: $reviewDays,
            proofImagesRequired: $proofImagesRequired,
        );
    }

    protected function activeCampaign(User $advertiser, string $reward = '0.50', int $slots = 10, array $countries = []): Campaign
    {
        $service = $this->campaignService();
        $campaign = $service->create($advertiser, $this->campaignInput($reward, $slots, $countries));
        $service->submitForReview($advertiser, $campaign);

        return $service->approve($this->moderator(), $campaign);
    }

    protected function campaignService(): CampaignService
    {
        return app(CampaignService::class);
    }

    protected function submissionService(): SubmissionService
    {
        return app(SubmissionService::class);
    }

    protected function balanceOf(User $user, string $type): int
    {
        (new WalletAccountProvisioner)->provisionUserAccounts($user);
        $account = WalletAccount::query()->where('user_id', $user->id)->where('account_type', $type)->sole();

        return (new LedgerBalanceReader)->currentBalance($account)->balance->atomic();
    }
}
