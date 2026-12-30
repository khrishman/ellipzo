<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * Countries and staff roles are reference data every install needs,
     * so `php artisan db:seed` (or `migrate --seed`) sets them up. The
     * rest only runs on a local or testing install: a sample user, the
     * countries in LOCAL_ENABLED_COUNTRIES opened, and the account in
     * LOCAL_STAFF_ADMIN_EMAIL made an administrator (if it exists yet).
     */
    public function run(): void
    {
        $this->call([
            CountrySeeder::class,
            RolePermissionSeeder::class,
        ]);

        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        if (! User::query()->where('email', 'test@example.com')->exists()) {
            User::factory()->create([
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);
        }

        $this->call([
            LocalCountrySeeder::class,
            LocalStaffSeeder::class,
        ]);
    }
}
