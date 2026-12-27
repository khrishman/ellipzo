<?php

use App\Domain\Wallet\Enums\WithdrawalStatus;
use App\Domain\Wallet\Models\WithdrawalRequest;
use App\Models\User;

test('a guest is sent to login', function () {
    $this->get('/withdrawals')->assertRedirect(route('login', absolute: false));
});

test('a suspended user is sent to the restricted page', function () {
    $user = User::factory()->suspended()->create();

    $this->actingAs($user)->get('/withdrawals')->assertRedirect(route('account.restricted', absolute: false));
});

test('the page shows balances, enabled methods and limits', function () {
    [$user] = $this->fundedWithdrawalUser(12_345_678);

    $this->actingAs($user)->get('/withdrawals')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('wallet/withdrawals/index')
            ->where('balances.available.formatted', '12.345678')
            ->where('balances.locked.formatted', '0.00')
            ->where('balances.paid.formatted', '0.00')
            ->where('canRequest', true)
            ->where('blockedReason', null)
            ->has('methods', 2)
            ->where('methods.0.key', 'esewa')
            ->where('methods.0.mode', 'manual')
            ->where('limits.minimum', '1.000000')
            ->has('withdrawals', 0));
});

test('an ineligible user sees why they cannot withdraw', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/withdrawals')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('canRequest', false)
            ->where('blockedReason', 'Your account is not eligible for withdrawals yet.'));
});

test('submitting the form requests a withdrawal', function () {
    [$user] = $this->fundedWithdrawalUser(20_000_000);

    $this->actingAs($user)
        ->post('/withdrawals', ['method' => 'esewa', 'destination' => '9812345678', 'amount' => '15'])
        ->assertRedirect(route('withdrawals.index', absolute: false))
        ->assertSessionHasNoErrors();

    $withdrawal = WithdrawalRequest::query()->sole();
    expect($withdrawal->user_id)->toBe($user->id)
        ->and($withdrawal->amount_atomic)->toBe(15_000_000);

    $this->actingAs($user)->get('/withdrawals')
        ->assertInertia(fn ($page) => $page
            ->where('balances.locked.formatted', '15.00')
            ->where('canRequest', false)
            ->where('withdrawals.0.status', 'pending')
            ->where('withdrawals.0.canCancel', true));
});

test('service refusals come back as errors on the right field', function () {
    [$user] = $this->fundedWithdrawalUser(2_000_000);

    $this->actingAs($user)
        ->from('/withdrawals')
        ->post('/withdrawals', ['method' => 'esewa', 'destination' => '0123', 'amount' => '1'])
        ->assertRedirect('/withdrawals')
        ->assertSessionHasErrors(['destination']);

    $this->actingAs($user)
        ->from('/withdrawals')
        ->post('/withdrawals', ['method' => 'esewa', 'destination' => '9812345678', 'amount' => '5'])
        ->assertSessionHasErrors(['amount' => 'You do not have enough available balance for this withdrawal.']);

    expect(WithdrawalRequest::query()->count())->toBe(0);
});

test('a user can cancel their own pending withdrawal from the page', function () {
    [$user] = $this->fundedWithdrawalUser(20_000_000);
    $withdrawal = $this->withdrawals()->request($user, 'esewa', '9812345678', '5');

    $this->actingAs($user)
        ->post("/withdrawals/{$withdrawal->id}/cancel")
        ->assertRedirect(route('withdrawals.index', absolute: false));

    expect($withdrawal->fresh()->status)->toBe(WithdrawalStatus::Cancelled);
});

test('someone else\'s withdrawal answers 404 and is left alone', function () {
    [$owner] = $this->fundedWithdrawalUser(20_000_000);
    $withdrawal = $this->withdrawals()->request($owner, 'esewa', '9812345678', '5');

    $this->actingAs($this->withdrawalEligibleUser())
        ->post("/withdrawals/{$withdrawal->id}/cancel")
        ->assertNotFound();

    expect($withdrawal->fresh()->status)->toBe(WithdrawalStatus::Pending);
});
