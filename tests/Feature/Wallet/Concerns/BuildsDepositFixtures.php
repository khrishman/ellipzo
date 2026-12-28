<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet\Concerns;

use App\Domain\Wallet\Services\DepositService;
use App\Models\Country;
use App\Models\CountryCapability;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;

/**
 * Shared builders for deposit tests. Sets up a receiving account for each
 * manual method and a default exchange rate, since a manual method is only
 * offered once its account is configured.
 */
trait BuildsDepositFixtures
{
    protected function configureDeposits(?string $defaultRate = '133.50'): void
    {
        Config::set('deposits.methods.esewa.account', '9800000001');
        Config::set('deposits.methods.khalti.account', '9800000002');
        Config::set('deposits.npr_per_usd', $defaultRate);
        Config::set('deposits.limits.minimum', '500');
        Config::set('deposits.limits.maximum_per_request', '100000');
        Config::set('deposits.limits.max_open_per_user', 3);
    }

    /**
     * Switches online payment on for both methods: eSewa with its
     * published test merchant (the config default) and Khalti with a
     * made-up sandbox key. Gateways are faked with Http::fake in tests.
     */
    protected function configureOnlineDeposits(): void
    {
        Config::set('deposits.methods.esewa.online', true);
        Config::set('deposits.methods.khalti.online', true);
        Config::set('deposits.gateways.esewa.environment', 'test');
        Config::set('deposits.gateways.esewa.product_code', 'EPAYTEST');
        Config::set('deposits.gateways.esewa.secret_key', '8gBm/:&EnhH.1/q');
        Config::set('deposits.gateways.khalti.environment', 'test');
        Config::set('deposits.gateways.khalti.secret_key', 'test_sandbox_key');
        Config::set('deposits.online.expires_minutes', 60);
        Config::set('deposits.online.recheck_minutes', 5);
        Config::set('deposits.online.review_after_hours', 24);
    }

    protected function enableCountryForDeposits(string $code = 'NP', bool $depositsEnabled = true, bool $advertisingEnabled = true): void
    {
        Country::query()->firstOrCreate(['code' => $code], ['name' => 'Test Country '.$code]);

        CountryCapability::query()->updateOrCreate(['country_code' => $code], [
            'registration_enabled' => true,
            'earning_enabled' => true,
            'advertising_enabled' => $advertisingEnabled,
            'deposits_enabled' => $depositsEnabled,
            'withdrawals_enabled' => false,
            'minimum_age' => 18,
        ]);
    }

    protected function depositor(string $country = 'NP', bool $depositsEnabled = true, bool $advertisingEnabled = true): User
    {
        $this->configureDeposits();
        $this->enableCountryForDeposits($country, $depositsEnabled, $advertisingEnabled);

        $user = User::factory()->create();
        $user->profile()->create(['date_of_birth' => now()->subYears(25)->toDateString(), 'country_code' => $country]);

        return $user->fresh();
    }

    protected function depositStaff(string $role = 'finance-operator'): User
    {
        (new RolePermissionSeeder)->run();

        $staff = User::factory()->create();
        $staff->assignRole($role);

        return $staff;
    }

    protected function deposits(): DepositService
    {
        return app(DepositService::class);
    }

    /**
     * A real 1x1 PNG, so the content sniffing in DepositService sees an
     * image without needing the GD extension.
     */
    protected function pngProof(string $name = 'proof.png'): UploadedFile
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        return UploadedFile::fake()->createWithContent($name, $png);
    }
}
