<?php

use App\Models\AuditEvent;
use App\Models\Country;
use App\Models\CountryCapability;
use App\Models\User;
use App\Support\CountryCapabilityResolver;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    (new RolePermissionSeeder)->run();
    Country::query()->create(['code' => 'NP', 'name' => 'Nepal']);
    CountryCapability::query()->create(['country_code' => 'NP']);
});

function settingsPayload(array $overrides = []): array
{
    return [
        'registration_enabled' => true,
        'earning_enabled' => true,
        'advertising_enabled' => true,
        'deposits_enabled' => true,
        'withdrawals_enabled' => false,
        'minimum_age' => 18,
        'notes' => 'Launch market',
        'reason' => 'Opening Nepal for advertisers.',
        ...$overrides,
    ];
}

test('settings need settings.manage', function () {
    $finance = User::factory()->create();
    $finance->assignRole('finance-operator');

    $this->actingAs($finance)->get('/admin/settings')->assertForbidden();
    $this->actingAs($finance)->put('/admin/settings/countries/NP', settingsPayload())->assertForbidden();

    expect(CountryCapability::find('NP')->advertising_enabled)->toBeFalse();
});

test('administrators see country settings and read-only config', function () {
    $admin = User::factory()->create();
    $admin->assignRole('administrator');

    $this->actingAs($admin)->get('/admin/settings')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/settings/index')
            ->has('countries', 1)
            ->where('countries.0.code', 'NP')
            ->where('countries.0.advertisingEnabled', false)
            ->has('config.campaigns')
            ->has('payoutMethods')
            ->has('depositMethods'));
});

test('changing a country updates what the app allows there and is audited', function () {
    $admin = User::factory()->create();
    $admin->assignRole('administrator');

    $this->actingAs($admin)->put('/admin/settings/countries/NP', settingsPayload())
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $resolved = app(CountryCapabilityResolver::class)->resolve('NP');
    expect($resolved->advertisingEnabled)->toBeTrue()
        ->and($resolved->depositsEnabled)->toBeTrue()
        ->and($resolved->withdrawalsEnabled)->toBeFalse();

    $event = AuditEvent::sole();
    expect($event->action)->toBe('country.capabilities_changed')
        ->and($event->before_state['advertising_enabled'])->toBeFalse()
        ->and($event->after_state['advertising_enabled'])->toBeTrue()
        ->and($event->after_state['country'])->toBe('NP')
        ->and($event->reason)->toBe('Opening Nepal for advertisers.');

    // A second change to the same country is recorded too.
    $this->actingAs($admin)->put('/admin/settings/countries/NP', settingsPayload(['withdrawals_enabled' => true]))->assertSessionHasNoErrors();
    expect(AuditEvent::count())->toBe(2);
});

test('saving without any change writes no audit event', function () {
    $admin = User::factory()->create();
    $admin->assignRole('administrator');
    $unchanged = settingsPayload([
        'registration_enabled' => false, 'earning_enabled' => false, 'advertising_enabled' => false,
        'deposits_enabled' => false, 'withdrawals_enabled' => false, 'notes' => '',
    ]);

    $this->actingAs($admin)->put('/admin/settings/countries/NP', $unchanged)->assertSessionHasNoErrors();

    expect(AuditEvent::count())->toBe(0);
});

test('country changes are validated', function () {
    $admin = User::factory()->create();
    $admin->assignRole('administrator');

    $this->actingAs($admin)->put('/admin/settings/countries/NP', settingsPayload(['minimum_age' => 5]))->assertSessionHasErrors('minimum_age');
    $this->actingAs($admin)->put('/admin/settings/countries/NP', settingsPayload(['reason' => '']))->assertSessionHasErrors('reason');
    $this->actingAs($admin)->put('/admin/settings/countries/ZZ', settingsPayload())->assertNotFound();

    expect(AuditEvent::count())->toBe(0);
});
