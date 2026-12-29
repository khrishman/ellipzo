<?php

use App\Enums\AccountStatus;
use App\Models\User;
use App\Models\UserConsent;
use Illuminate\Support\Facades\Config;

beforeEach(function () {
    Config::set('legal.documents.terms', ['title' => 'Terms of Service', 'version' => 'test-terms-v1', 'published' => true]);
    Config::set('legal.documents.privacy', ['title' => 'Privacy Policy', 'version' => 'test-privacy-v1', 'published' => true]);
    Config::set('legal.required_documents', ['terms', 'privacy']);
});

test('guests are sent to log in', function () {
    $this->get('/legal-acceptance')->assertRedirect('/login');
    $this->post('/legal-acceptance', ['accept' => true])->assertRedirect('/login');
});

test('the page lists the documents the user has not accepted at their current version', function () {
    $user = User::factory()->create();
    UserConsent::recordAcceptance($user, 'privacy', 'test');

    $this->actingAs($user)->get('/legal-acceptance')->assertInertia(
        fn ($page) => $page->component('account/legal-acceptance')
            ->has('documents', 1)
            ->where('documents.0', ['slug' => 'terms', 'title' => 'Terms of Service', 'version' => 'test-terms-v1'])
    );
});

test('accepting records every pending document at its current version', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/legal-acceptance', ['accept' => '1'])
        ->assertRedirect(route('legal.acceptance.show'))
        ->assertSessionHas('status', 'legal-accepted');

    $rows = UserConsent::query()->where('user_id', $user->id)->orderBy('document')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('document')->all())->toBe(['privacy', 'terms'])
        ->and($rows->pluck('version')->all())->toBe(['test-privacy-v1', 'test-terms-v1'])
        ->and($rows->pluck('method')->unique()->all())->toBe(['acceptance_page']);

    $this->actingAs($user)->get('/legal-acceptance')->assertInertia(
        fn ($page) => $page->has('documents', 0)->where('status', 'legal-accepted')
    );
});

test('an updated version asks again and is recorded alongside the old one', function () {
    $user = User::factory()->create();
    UserConsent::recordAcceptance($user, 'terms', 'test');
    UserConsent::recordAcceptance($user, 'privacy', 'test');

    Config::set('legal.documents.terms.version', 'test-terms-v2');

    $this->actingAs($user)->get('/legal-acceptance')->assertInertia(
        fn ($page) => $page->has('documents', 1)->where('documents.0.version', 'test-terms-v2')
    );

    $this->actingAs($user)->post('/legal-acceptance', ['accept' => '1'])->assertSessionHasNoErrors();

    expect(UserConsent::query()->where('user_id', $user->id)->where('document', 'terms')->pluck('version')->sort()->values()->all())
        ->toBe(['test-terms-v1', 'test-terms-v2'])
        ->and(UserConsent::query()->where('user_id', $user->id)->where('document', 'privacy')->count())->toBe(1);
});

test('nothing is recorded unless the box is ticked', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/legal-acceptance', [])
        ->assertSessionHasErrors('accept');

    expect(UserConsent::query()->where('user_id', $user->id)->count())->toBe(0);
});

test('the version recorded always comes from config, never the request', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post('/legal-acceptance', [
        'accept' => '1',
        'version' => 'forged',
        'documents' => ['cookies'],
    ]);

    expect(UserConsent::query()->where('user_id', $user->id)->pluck('version')->all())
        ->not->toContain('forged')
        ->and(UserConsent::query()->where('user_id', $user->id)->pluck('document')->all())
        ->not->toContain('cookies');
});

test('unpublished documents are never offered or recorded', function () {
    Config::set('legal.documents.privacy.published', false);
    $user = User::factory()->create();

    $this->actingAs($user)->get('/legal-acceptance')->assertInertia(
        fn ($page) => $page->has('documents', 1)->where('documents.0.slug', 'terms')
    );

    $this->actingAs($user)->post('/legal-acceptance', ['accept' => '1']);

    expect(UserConsent::query()->where('user_id', $user->id)->pluck('document')->all())->toBe(['terms']);
});

test('accepting clears the legal requirement on the dashboard', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post('/legal-acceptance', ['accept' => '1']);

    $this->actingAs($user)->get('/dashboard')->assertInertia(
        fn ($page) => $page->where(
            'eligibility.missingRequirements',
            fn ($requirements) => collect($requirements)->doesntContain('code', 'legal_consent_required')
        )
    );
});

test('a suspended account cannot use the page', function () {
    $user = User::factory()->create();
    $user->forceFill(['account_status' => AccountStatus::Suspended])->save();

    $this->actingAs($user)->post('/legal-acceptance', ['accept' => '1']);

    expect(UserConsent::query()->where('user_id', $user->id)->count())->toBe(0);
});
