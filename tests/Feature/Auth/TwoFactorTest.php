<?php

use App\Models\User;
use App\Support\TwoFactor\Totp;
use App\Support\TwoFactor\TwoFactorAuthenticator;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Carbon;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

/** @return array{0: User, 1: list<string>} */
function userWithTwoFactor(array $attributes = []): array
{
    $user = User::factory()->create(['password' => 'Password!123', ...$attributes]);
    $twoFactor = app(TwoFactorAuthenticator::class);
    $secret = $twoFactor->begin($user);
    $codes = $twoFactor->confirm($user, Totp::codeAt($secret, Totp::currentStep() - 1));

    return [$user->fresh(), $codes];
}

function currentCode(User $user, int $offset = 0): string
{
    return Totp::codeAt((string) $user->fresh()->two_factor_secret, Totp::currentStep() + $offset);
}

test('a user sets up two-step login from Settings > Security and gets recovery codes once', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/settings/security')->assertOk()
        ->assertInertia(fn ($page) => $page->component('settings/security')->where('twoFactor.enabled', false)->where('twoFactor.setup', null));

    $this->actingAs($user)->post('/settings/security/two-factor')->assertRedirect();

    $this->actingAs($user)->get('/settings/security')
        ->assertInertia(fn ($page) => $page->where('twoFactor.setup.otpauthUrl', fn ($url) => str_starts_with($url, 'otpauth://totp/')));

    $this->actingAs($user)->post('/settings/security/two-factor/confirm', ['code' => '000000'])
        ->assertSessionHasErrors('code');

    $this->actingAs($user)->post('/settings/security/two-factor/confirm', ['code' => currentCode($user)])
        ->assertSessionHas('status', 'two-factor-enabled');

    $this->actingAs($user)->get('/settings/security')
        ->assertInertia(fn ($page) => $page->where('twoFactor.enabled', true)->has('recoveryCodes', 8)->where('twoFactor.recoveryCodesLeft', 8));

    // Shown once only.
    $this->actingAs($user)->get('/settings/security')->assertInertia(fn ($page) => $page->where('recoveryCodes', null));

    $user->refresh();
    expect($user->hasTwoFactorEnabled())->toBeTrue()
        ->and($user->getRawOriginal('two_factor_secret'))->not->toBe($user->two_factor_secret)
        ->and($user->toArray())->not->toHaveKey('two_factor_secret');
});

test('logging in with two-step login asks for the code before signing in', function () {
    [$user] = userWithTwoFactor();

    $this->post('/login', ['email' => $user->email, 'password' => 'Password!123'])
        ->assertRedirect(route('two-factor.challenge'));
    $this->assertGuest();

    $this->get('/two-factor-challenge')->assertOk()->assertInertia(fn ($page) => $page->component('auth/two-factor-challenge'));

    $this->post('/two-factor-challenge', ['code' => '123456'])->assertSessionHasErrors('code');
    $this->assertGuest();

    $this->post('/two-factor-challenge', ['code' => currentCode($user)])
        ->assertRedirect(route('dashboard', absolute: false));
    $this->assertAuthenticatedAs($user);
});

test('a code cannot be used twice', function () {
    [$user] = userWithTwoFactor();
    $code = currentCode($user);

    $this->post('/login', ['email' => $user->email, 'password' => 'Password!123']);
    $this->post('/two-factor-challenge', ['code' => $code]);
    $this->assertAuthenticatedAs($user);
    $this->post('/logout');

    $this->post('/login', ['email' => $user->email, 'password' => 'Password!123']);
    $this->post('/two-factor-challenge', ['code' => $code])->assertSessionHasErrors('code');
    $this->assertGuest();
});

test('a recovery code works once', function () {
    [$user, $codes] = userWithTwoFactor();

    $this->post('/login', ['email' => $user->email, 'password' => 'Password!123']);
    $this->post('/two-factor-challenge', ['recovery_code' => strtoupper($codes[0])])->assertRedirect(route('dashboard', absolute: false));
    $this->assertAuthenticatedAs($user);
    $this->post('/logout');

    expect(app(TwoFactorAuthenticator::class)->remainingRecoveryCodes($user->fresh()))->toBe(7);

    $this->post('/login', ['email' => $user->email, 'password' => 'Password!123']);
    $this->post('/two-factor-challenge', ['recovery_code' => $codes[0]])->assertSessionHasErrors('code');
    $this->assertGuest();
});

test('the code step expires and cannot be reached without a password first', function () {
    [$user] = userWithTwoFactor();

    $this->get('/two-factor-challenge')->assertRedirect(route('login'));

    $this->post('/login', ['email' => $user->email, 'password' => 'Password!123']);
    Carbon::setTestNow(now()->addMinutes(11));

    $this->post('/two-factor-challenge', ['code' => currentCode($user)])->assertRedirect(route('login'));
    $this->assertGuest();
    Carbon::setTestNow();
});

test('the code step is rate limited', function () {
    [$user] = userWithTwoFactor();
    $this->post('/login', ['email' => $user->email, 'password' => 'Password!123']);

    foreach (range(1, 5) as $ignored) {
        $this->post('/two-factor-challenge', ['code' => '000000']);
    }

    $this->post('/two-factor-challenge', ['code' => currentCode($user)])->assertStatus(429);
    $this->assertGuest();
});

test('Google sign-in also asks for the code', function () {
    [$user] = userWithTwoFactor();
    $user->oauthIdentities()->create(['provider' => 'google', 'provider_user_id' => 'google-123']);

    Socialite::shouldReceive('driver->user')->once()->andReturn(SocialiteUser::fake([
        'id' => 'google-123',
        'name' => $user->name,
        'email' => $user->email,
        'email_verified' => true,
    ]));

    $this->get('/auth/google/callback')->assertRedirect(route('two-factor.challenge'));
    $this->assertGuest();
});

test('turning two-step login off or making new codes needs a current code', function () {
    [$user] = userWithTwoFactor();

    $this->actingAs($user)->post('/settings/security/two-factor/recovery-codes', ['code' => '000000'])
        ->assertSessionHasErrors('regenerate_code');
    $this->actingAs($user)->post('/settings/security/two-factor/recovery-codes', ['code' => currentCode($user)])
        ->assertSessionHas('status', 'recovery-codes-regenerated');

    $this->actingAs($user)->delete('/settings/security/two-factor', ['code' => '000000'])->assertSessionHasErrors('disable_code');
    expect($user->fresh()->hasTwoFactorEnabled())->toBeTrue();

    $this->actingAs($user)->delete('/settings/security/two-factor', ['code' => currentCode($user, 1)])
        ->assertSessionHas('status', 'two-factor-disabled');
    expect($user->fresh()->hasTwoFactorEnabled())->toBeFalse()
        ->and($user->fresh()->two_factor_secret)->toBeNull();
});

test('staff must turn on two-step login before the admin area opens, when the setting is on', function () {
    (new RolePermissionSeeder)->run();
    $admin = User::factory()->create();
    $admin->assignRole('administrator');
    $member = User::factory()->create();

    $this->actingAs($admin)->get('/admin')->assertOk();

    config(['two_factor.required_for_staff' => true]);

    $this->actingAs($admin)->get('/admin')->assertRedirect(route('settings.security.show'));
    $this->actingAs($admin)->get('/settings/security')->assertInertia(fn ($page) => $page->where('requiredForStaff', true));
    $this->actingAs($member)->get('/admin')->assertForbidden();

    [$secured] = userWithTwoFactor();
    $secured->assignRole('administrator');
    $this->actingAs($secured)->get('/admin')->assertOk();
});
