<?php

use App\Models\CountryCapability;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Config;
use Spatie\Permission\Models\Role;

test('db:seed sets up countries and staff roles, so a fresh install has the reference data it needs', function () {
    Config::set('local.enabled_countries', '');

    $this->seed(DatabaseSeeder::class);

    expect(CountryCapability::count())->toBeGreaterThan(200)
        ->and(CountryCapability::query()->where('advertising_enabled', true)->count())->toBe(0)
        ->and(Role::query()->where('name', 'administrator')->exists())->toBeTrue();
});

test('on a local or testing install it opens LOCAL_ENABLED_COUNTRIES and promotes LOCAL_STAFF_ADMIN_EMAIL', function () {
    $admin = User::factory()->create(['email' => 'me@example.test']);
    Config::set('local.enabled_countries', 'np, in');
    Config::set('staff.local_admin_email', 'me@example.test');

    $this->seed(DatabaseSeeder::class);

    $open = CountryCapability::query()->where('advertising_enabled', true)->where('registration_enabled', true)->pluck('country_code')->sort()->values()->all();
    expect($open)->toBe(['IN', 'NP'])
        ->and($admin->fresh()->hasRole('administrator'))->toBeTrue();
});

test('seeding twice is safe', function () {
    Config::set('local.enabled_countries', 'NP');

    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(User::query()->where('email', 'test@example.com')->count())->toBe(1);
});

test('outside local and testing it seeds only reference data', function () {
    Config::set('local.enabled_countries', 'NP');
    $this->app['env'] = 'production';

    // Run the seeder directly: db:seed itself stops to ask for
    // confirmation in production.
    $this->app->make(DatabaseSeeder::class)->setContainer($this->app)->__invoke();

    expect(CountryCapability::query()->where('advertising_enabled', true)->count())->toBe(0)
        ->and(User::query()->where('email', 'test@example.com')->exists())->toBeFalse();
});
