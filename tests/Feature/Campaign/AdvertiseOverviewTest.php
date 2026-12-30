<?php

use App\Models\CountryCapability;
use App\Models\User;

// ---------------------------------------------------------------------
// /advertise: the link in the app's navigation
// ---------------------------------------------------------------------

test('a guest on /advertise sees what advertising on Ellipzo is, not a placeholder', function () {
    $this->get('/advertise')->assertOk()->assertInertia(fn ($page) => $page
        ->component('public/advertise')
        ->where('platformFeePercent', '10')
        ->where('platformFeeMode', 'on_top'));
});

test('a signed-in user on /advertise goes to their advertising overview', function () {
    $this->actingAs($this->eligibleUser())->get('/advertise')->assertRedirect('/advertise/overview');
});

test('guests are sent to log in from the overview', function () {
    $this->get('/advertise/overview')->assertRedirect('/login');
});

// ---------------------------------------------------------------------
// Overview contents
// ---------------------------------------------------------------------

test('the overview shows balances, campaign counts, submissions to review and recent campaigns', function () {
    $advertiser = $this->fundedAdvertiser(10_000_000);
    $active = $this->activeCampaign($advertiser, '0.50', 4);
    $this->campaignService()->create($advertiser, $this->campaignInput(title: 'Still a draft'));
    $this->submissionService()->submit($this->eligibleUser(), $active, 'Done as @ram', null);

    // Another advertiser's campaign is never counted.
    $this->activeCampaign($this->fundedAdvertiser(), '0.25', 2);

    $this->actingAs($advertiser)->get('/advertise/overview')->assertOk()->assertInertia(fn ($page) => $page
        ->component('advertise/overview')
        ->where('balances.available.formatted', '7.80')
        ->where('balances.reserved.formatted', '2.20')
        ->where('counts.active', 1)
        ->where('counts.draft', 1)
        ->where('counts.pending_review', 0)
        ->where('pendingReviews', 1)
        ->has('recentCampaigns', 2)
        ->where('readiness.canAdvertise', true));
});

test('an advertiser in a country that is closed for advertising is told why, step by step', function () {
    $user = $this->eligibleUser();
    CountryCapability::query()->whereKey('NP')->update(['advertising_enabled' => false]);

    $this->actingAs($user)->get('/advertise/overview')->assertInertia(fn ($page) => $page
        ->where('readiness.canAdvertise', false)
        ->where('readiness.canAddFunds', false)
        ->where('readiness.steps.0.key', 'profile')
        ->where('readiness.steps.0.done', true)
        ->where('readiness.steps.1.key', 'terms')
        ->where('readiness.steps.1.done', true)
        ->where('readiness.steps.2.key', 'country')
        ->where('readiness.steps.2.done', true)
        ->where('readiness.steps.4.key', 'advertising')
        ->where('readiness.steps.4.done', false)
        ->where('readiness.steps.4.localHint', null));
});

test('a user with no country yet is pointed at their profile', function () {
    $this->openCountry();
    $user = User::factory()->create();

    $this->actingAs($user)->get('/advertise/overview')->assertInertia(fn ($page) => $page
        ->where('readiness.canAdvertise', false)
        ->where('readiness.steps.0.key', 'profile')
        ->where('readiness.steps.0.done', false)
        ->where('readiness.steps.0.href', '/settings/profile'));
});

test('a user who has not accepted the current terms is pointed at the accept page', function () {
    config()->set('legal.documents.terms.published', true);
    config()->set('legal.documents.terms.version', 'v-new');

    $this->actingAs($this->eligibleUser())->get('/advertise/overview')->assertInertia(fn ($page) => $page
        ->where('readiness.canAdvertise', false)
        ->where('readiness.steps.1.key', 'terms')
        ->where('readiness.steps.1.done', false)
        ->where('readiness.steps.1.href', '/legal-acceptance'));
});

test('funds count as set up only when the country allows deposits and a method has an account', function () {
    $user = $this->eligibleUser();
    CountryCapability::query()->whereKey('NP')->update(['deposits_enabled' => true]);
    config()->set('deposits.methods.esewa.account', null);
    config()->set('deposits.methods.khalti.account', null);

    $funds = fn () => collect($this->actingAs($user)->get('/advertise/overview')->viewData('page')['props']['readiness']['steps'])
        ->firstWhere('key', 'funds');

    expect($funds()['done'])->toBeFalse();

    config()->set('deposits.methods.esewa.account', '9800000000');

    expect($funds()['done'])->toBeTrue();
});

test('on a local install, steps that come from setup say which command or setting fixes them', function () {
    $user = $this->eligibleUser();
    CountryCapability::query()->whereKey('NP')->update(['advertising_enabled' => false]);
    config()->set('deposits.methods.esewa.account', null);
    config()->set('deposits.methods.khalti.account', null);
    app()->detectEnvironment(fn () => 'local');

    $steps = collect($this->actingAs($user)->get('/advertise/overview')->viewData('page')['props']['readiness']['steps'])->keyBy('key');

    expect($steps['advertising']['localHint'])->toContain('php artisan country:enable NP')
        ->and($steps['funds']['localHint'])->toContain('country:enable NP')
        ->and($steps['profile']['localHint'])->toBeNull();

    CountryCapability::query()->whereKey('NP')->update(['advertising_enabled' => true, 'deposits_enabled' => true]);
    $steps = collect($this->actingAs($user)->get('/advertise/overview')->viewData('page')['props']['readiness']['steps'])->keyBy('key');

    expect($steps['funds']['localHint'])->toContain('DEPOSIT_ESEWA_ACCOUNT');
});
