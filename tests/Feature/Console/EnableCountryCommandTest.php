<?php

use App\Models\Country;
use App\Models\CountryCapability;

beforeEach(function () {
    Country::query()->create(['code' => 'NP', 'name' => 'Nepal']);
    Country::query()->create(['code' => 'IN', 'name' => 'India']);
    CountryCapability::query()->create([
        'country_code' => 'NP',
        'registration_enabled' => false,
        'earning_enabled' => false,
        'advertising_enabled' => false,
        'deposits_enabled' => false,
        'withdrawals_enabled' => false,
        'minimum_age' => 21,
    ]);
});

test('country:enable opens every feature in a country and keeps its minimum age', function () {
    $this->artisan('country:enable', ['codes' => ['np']])
        ->expectsOutputToContain('Nepal (NP): open for registration, earning, advertising, deposits, withdrawals.')
        ->assertSuccessful();

    $row = CountryCapability::query()->findOrFail('NP');
    expect($row->registration_enabled && $row->earning_enabled && $row->advertising_enabled && $row->deposits_enabled && $row->withdrawals_enabled)->toBeTrue()
        ->and($row->minimum_age)->toBe(21);
});

test('--only changes just the named features, and --disable closes them', function () {
    $this->artisan('country:enable', ['codes' => ['NP'], '--only' => ['advertising', 'deposits']])->assertSuccessful();

    $row = CountryCapability::query()->findOrFail('NP');
    expect($row->advertising_enabled)->toBeTrue()
        ->and($row->deposits_enabled)->toBeTrue()
        ->and($row->registration_enabled)->toBeFalse();

    $this->artisan('country:enable', ['codes' => ['NP'], '--only' => ['deposits'], '--disable' => true])->assertSuccessful();

    $row->refresh();
    expect($row->deposits_enabled)->toBeFalse()->and($row->advertising_enabled)->toBeTrue();
});

test('a country with no capability row yet gets one, closed apart from what was asked', function () {
    $this->artisan('country:enable', ['codes' => ['IN'], '--only' => ['registration']])->assertSuccessful();

    $row = CountryCapability::query()->findOrFail('IN');
    expect($row->registration_enabled)->toBeTrue()
        ->and($row->advertising_enabled)->toBeFalse()
        ->and($row->minimum_age)->toBe(18);
});

test('unknown codes and features are refused', function () {
    $this->artisan('country:enable', ['codes' => ['ZZ']])->expectsOutputToContain('ZZ: not a known country code.')->assertFailed();
    $this->artisan('country:enable', ['codes' => ['NP'], '--only' => ['banking']])->assertExitCode(2);

    expect(CountryCapability::query()->findOrFail('NP')->registration_enabled)->toBeFalse();
});

test('with no countries seeded it says to run the seeder', function () {
    CountryCapability::query()->delete();
    Country::query()->delete();

    $this->artisan('country:enable', ['codes' => ['NP']])->expectsOutputToContain('php artisan db:seed')->assertFailed();
});
