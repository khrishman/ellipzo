<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;

/**
 * Convenience only: opens the countries listed in LOCAL_ENABLED_COUNTRIES
 * for every feature, so a fresh local database (where CountrySeeder
 * leaves every country closed) can be used straight away.
 *
 * Refuses to run outside local/testing, like LocalStaffSeeder: on a
 * server, countries are opened on purpose with `php artisan country:enable`.
 */
class LocalCountrySeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->info('LocalCountrySeeder: skipped (environment is not local/testing).');

            return;
        }

        $codes = array_values(array_filter(array_map(
            fn (string $code): string => mb_strtoupper(trim($code)),
            explode(',', (string) config('local.enabled_countries', '')),
        )));

        if ($codes === []) {
            $this->command?->info('LocalCountrySeeder: skipped (LOCAL_ENABLED_COUNTRIES is not set).');

            return;
        }

        Artisan::call('country:enable', ['codes' => $codes]);

        $this->command?->info('LocalCountrySeeder: '.trim(Artisan::output()));
    }
}
