<?php

use App\Domain\Referral\Models\Referral;
use App\Domain\Referral\Services\PendingReferral;
use App\Domain\Referral\Services\ReferralService;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->publishLegalDocuments();
    config([
        'referrals.enabled' => true,
        'referrals.commission_percent' => '5',
        'referrals.commission_days' => 365,
        'referrals.daily_signup_limit' => 25,
    ]);
});

function registerAs(string $email = 'friend@example.com'): void
{
    test()->post('/register', [
        'name' => 'Sita Sharma',
        'email' => $email,
        'password' => 'Password!123',
        'password_confirmation' => 'Password!123',
        'terms' => true,
    ])->assertRedirect(route('dashboard', absolute: false));
}

test('each user gets one 8 character code that never changes', function () {
    $user = User::factory()->create();

    $code = $this->referrals()->codeFor($user);

    expect($code)->toMatch('/^[A-HJ-NP-Z2-9]{8}$/')
        ->and($this->referrals()->codeFor($user->fresh()))->toBe($code)
        ->and($user->fresh()->referral_code)->toBe($code)
        ->and($this->referrals()->codeFor(User::factory()->create()))->not->toBe($code);
});

test('codes are matched without caring about case or spaces', function () {
    $user = User::factory()->create();
    $code = $this->referrals()->codeFor($user);

    expect($this->referrals()->referrerFor('  '.strtolower($code).' ')?->id)->toBe($user->id)
        ->and(ReferralService::normalizeCode('short'))->toBeNull()
        ->and(ReferralService::normalizeCode('ABCDEFG0'))->toBeNull();
});

test('signing up through an invite link records the referral', function () {
    $referrer = User::factory()->create();
    $code = $this->referrals()->codeFor($referrer);

    $this->get('/r/'.$code)->assertRedirect(route('register', absolute: false));
    registerAs();

    $friend = User::query()->where('email', 'friend@example.com')->sole();
    $referral = Referral::query()->sole();

    expect($referral->referrer_id)->toBe($referrer->id)
        ->and($referral->referred_id)->toBe($friend->id)
        ->and($referral->commission_bps)->toBe(500)
        ->and($referral->commission_ends_at->toDateString())->toBe(now()->addDays(365)->toDateString())
        ->and(session(PendingReferral::SESSION_KEY))->toBeNull();
});

test('the invite code is also read from a cookie after the session is gone', function () {
    $referrer = User::factory()->create();
    $code = $this->referrals()->codeFor($referrer);

    $this->withCookie(PendingReferral::COOKIE, $code);
    registerAs();

    expect(Referral::query()->sole()->referrer_id)->toBe($referrer->id);
});

test('the invite link sets a cookie that lasts for the configured days', function () {
    config(['referrals.cookie_days' => 30]);
    $code = $this->referrals()->codeFor(User::factory()->create());

    $response = $this->get('/r/'.$code);

    $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === PendingReferral::COOKIE);
    expect($cookie)->not->toBeNull()
        ->and($cookie->getExpiresTime())->toBeGreaterThan(now()->addDays(29)->timestamp);
});

test('a ?ref= code on the sign-up page works too and names who invited them', function () {
    $referrer = User::factory()->create(['name' => 'Ram Bahadur Karki']);
    $code = $this->referrals()->codeFor($referrer);

    $this->get('/register?ref='.strtolower($code))
        ->assertInertia(fn ($page) => $page->component('auth/register')->where('invitedBy', 'Ram'));

    registerAs();

    expect(Referral::query()->sole()->referrer_id)->toBe($referrer->id);
});

test('the sign-up page names nobody without an invite', function () {
    $this->get('/register')
        ->assertInertia(fn ($page) => $page->component('auth/register')->where('invitedBy', null));
});

test('an unknown code is ignored and the sign-up still works', function () {
    $this->get('/r/ABCDEFGH')->assertRedirect(route('register', absolute: false));
    registerAs();

    expect(User::query()->where('email', 'friend@example.com')->exists())->toBeTrue()
        ->and(Referral::query()->count())->toBe(0);
});

test('a suspended or closed account’s code is ignored', function (string $status) {
    $referrer = User::factory()->create();
    $code = $this->referrals()->codeFor($referrer);
    DB::table('users')->where('id', $referrer->id)->update(['account_status' => $status]);

    $this->withCookie(PendingReferral::COOKIE, $code);
    registerAs();

    expect(Referral::query()->count())->toBe(0);
})->with(['suspended', 'closed']);

test('no referral is recorded while referrals are turned off', function () {
    config(['referrals.enabled' => false]);
    $code = $this->referrals()->codeFor(User::factory()->create());

    $this->withCookie(PendingReferral::COOKIE, $code);
    registerAs();

    expect(Referral::query()->count())->toBe(0);
});

test('someone already signed in who opens an invite link goes to their dashboard', function () {
    $code = $this->referrals()->codeFor(User::factory()->create());

    $this->actingAs(User::factory()->create())
        ->get('/r/'.$code)
        ->assertRedirect(route('dashboard', absolute: false));

    expect(session(PendingReferral::SESSION_KEY))->toBeNull();
});

test('nobody can refer themselves or be referred twice', function () {
    $referrer = User::factory()->create();
    $other = User::factory()->create();
    $friend = User::factory()->create();

    $self = DB::transaction(fn () => $this->referrals()->attachWithinTransaction($referrer, $this->referrals()->codeFor($referrer)));
    $first = DB::transaction(fn () => $this->referrals()->attachWithinTransaction($friend, $this->referrals()->codeFor($referrer)));
    $second = DB::transaction(fn () => $this->referrals()->attachWithinTransaction($friend, $this->referrals()->codeFor($other)));

    expect($self)->toBeNull()
        ->and($first)->not->toBeNull()
        ->and($second)->toBeNull()
        ->and(Referral::query()->sole()->referrer_id)->toBe($referrer->id);
});

test('one code picks up at most the daily limit of new referrals', function () {
    config(['referrals.daily_signup_limit' => 2]);
    $referrer = User::factory()->create();
    $code = $this->referrals()->codeFor($referrer);

    $attach = fn () => DB::transaction(fn () => $this->referrals()->attachWithinTransaction(User::factory()->create(), $code));

    expect($attach())->not->toBeNull()
        ->and($attach())->not->toBeNull()
        ->and($attach())->toBeNull();

    $this->travel(25)->hours();

    expect($attach())->not->toBeNull()
        ->and(Referral::query()->count())->toBe(3);
});

test('a commission period of 0 days has no end date', function () {
    config(['referrals.commission_days' => 0]);
    $referrer = User::factory()->create();
    $friend = User::factory()->create();

    $referral = $this->refer($referrer, $friend);

    expect($referral->commission_ends_at)->toBeNull()
        ->and($referral->paysCommissionAt(now()->addYears(10)))->toBeTrue();
});

test('a bad commission percent fails instead of paying the wrong amount', function (string $value) {
    config(['referrals.commission_percent' => $value]);

    $this->refer(User::factory()->create(), User::factory()->create());
})->with(['abc', '5.555', '101', '-1'])->throws(InvalidArgumentException::class);

test('signing up with Google through an invite link records the referral', function () {
    $referrer = User::factory()->create();
    $code = $this->referrals()->codeFor($referrer);

    $this->get('/r/'.$code);
    session()->put('oauth_pending', [
        'provider' => 'google',
        'provider_user_id' => 'google-123',
        'email' => 'friend@example.com',
        'name' => 'Sita Sharma',
        'expires_at' => now('UTC')->addMinutes(10)->timestamp,
    ]);

    $this->post('/auth/google/complete', ['terms' => true])->assertRedirect(route('dashboard', absolute: false));

    $friend = User::query()->where('email', 'friend@example.com')->sole();
    expect(Referral::query()->sole()->referred_id)->toBe($friend->id);
});
