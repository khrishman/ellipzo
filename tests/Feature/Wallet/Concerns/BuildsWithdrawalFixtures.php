<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet\Concerns;

use App\Domain\Wallet\Data\UserWalletAccounts;
use App\Domain\Wallet\Models\WalletAccount;
use App\Domain\Wallet\Services\LedgerBalanceReader;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Domain\Wallet\Services\WithdrawalService;
use App\Models\Country;
use App\Models\CountryCapability;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

/**
 * Shared builders for withdrawal tests. Relies on
 * BuildsAdministrativeAdjustmentFixtures::fundAccount() for real,
 * ledger-posted balances - never a direct balance write.
 */
trait BuildsWithdrawalFixtures
{
    protected function enableCountryForWithdrawals(string $code = 'NP', bool $withdrawalsEnabled = true): void
    {
        Country::query()->firstOrCreate(['code' => $code], ['name' => 'Test Country '.$code]);

        CountryCapability::query()->updateOrCreate(['country_code' => $code], [
            'registration_enabled' => true,
            'earning_enabled' => true,
            'advertising_enabled' => false,
            'deposits_enabled' => false,
            'withdrawals_enabled' => $withdrawalsEnabled,
            'minimum_age' => 18,
        ]);
    }

    protected function withdrawalEligibleUser(string $country = 'NP', bool $withdrawalsEnabled = true): User
    {
        $this->enableCountryForWithdrawals($country, $withdrawalsEnabled);

        $user = User::factory()->create();
        $user->profile()->create(['date_of_birth' => now()->subYears(25)->toDateString(), 'country_code' => $country]);

        return $user->fresh();
    }

    /**
     * @return array{0: User, 1: UserWalletAccounts}
     */
    protected function fundedWithdrawalUser(int $availableAtomic = 50_000_000): array
    {
        $user = $this->withdrawalEligibleUser();
        $accounts = (new WalletAccountProvisioner)->provisionUserAccounts($user);

        if ($availableAtomic > 0) {
            $this->fundAccount($accounts->earningAvailable, $availableAtomic);
        }

        return [$user, $accounts];
    }

    protected function payoutStaff(string $role = 'finance-operator'): User
    {
        (new RolePermissionSeeder)->run();

        $staff = User::factory()->create();
        $staff->assignRole($role);

        return $staff;
    }

    protected function withdrawals(): WithdrawalService
    {
        return app(WithdrawalService::class);
    }

    protected function balanceAtomic(WalletAccount $account): int
    {
        return (new LedgerBalanceReader)->currentBalance($account)->balance->atomic();
    }
}
