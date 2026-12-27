<?php

use App\Domain\Wallet\Enums\WithdrawalStatus;

test('the payout queue needs withdrawals.review', function () {
    $this->actingAs($this->payoutStaff('moderator'))->get('/admin/payouts')->assertForbidden();
    $this->actingAs($this->withdrawalEligibleUser())->get('/admin/payouts')->assertForbidden();
});

test('finance staff see open withdrawals oldest first', function () {
    $staff = $this->payoutStaff();
    [$first] = $this->fundedWithdrawalUser();
    [$second] = $this->fundedWithdrawalUser();
    $older = $this->withdrawals()->request($first, 'esewa', '9812345678', '5');
    $this->travel(1)->minutes();
    $this->withdrawals()->request($second, 'khalti', '9812345679', '7.50');

    $this->actingAs($staff)->get('/admin/payouts')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/payouts/index')
            ->where('filter', 'open')
            ->where('canProcess', true)
            ->has('withdrawals', 2)
            ->where('withdrawals.0.id', $older->id)
            ->where('withdrawals.0.destination', '9812345678')
            ->where('withdrawals.0.payoutMode', 'manual')
            ->where('withdrawals.0.payoutCurrency', 'NPR')
            ->where('withdrawals.1.amount.formatted', '7.50'));
});

test('staff can claim, pay and reject from the queue', function () {
    $staff = $this->payoutStaff();
    [$payUser] = $this->fundedWithdrawalUser();
    [$rejectUser] = $this->fundedWithdrawalUser();
    $toPay = $this->withdrawals()->request($payUser, 'esewa', '9812345678', '5');
    $toReject = $this->withdrawals()->request($rejectUser, 'esewa', '9812345679', '5');

    $this->actingAs($staff)->from('/admin/payouts')->post("/admin/payouts/{$toPay->id}/claim")
        ->assertRedirect('/admin/payouts')->assertSessionHasNoErrors();
    $this->actingAs($staff)->from('/admin/payouts')->post("/admin/payouts/{$toPay->id}/paid", ['reference' => 'ESW-77', 'payout_amount' => '667'])
        ->assertSessionHasNoErrors();
    $this->actingAs($staff)->from('/admin/payouts')->post("/admin/payouts/{$toReject->id}/reject", ['reason' => 'The eSewa ID did not match the name.'])
        ->assertSessionHasNoErrors();

    expect($toPay->fresh()->status)->toBe(WithdrawalStatus::Paid)
        ->and($toPay->fresh()->payout_amount_minor)->toBe(66_700)
        ->and($toReject->fresh()->status)->toBe(WithdrawalStatus::Rejected);

    $this->actingAs($staff)->get('/admin/payouts?status=paid')
        ->assertInertia(fn ($page) => $page
            ->where('filter', 'paid')
            ->has('withdrawals', 1)
            ->where('withdrawals.0.reference', 'ESW-77')
            ->where('withdrawals.0.payoutAmount', '667.00 NPR'));
});

test('refusals are shown as an error instead of failing the page', function () {
    $staff = $this->payoutStaff();
    [$user] = $this->fundedWithdrawalUser();
    $withdrawal = $this->withdrawals()->request($user, 'esewa', '9812345678', '5');

    $this->actingAs($staff)->from('/admin/payouts')->post("/admin/payouts/{$withdrawal->id}/paid", ['reference' => 'ESW-1', 'payout_amount' => '650'])
        ->assertRedirect('/admin/payouts')
        ->assertSessionHasErrors(['withdrawal' => 'This withdrawal can no longer be changed that way.']);
});

test('processing actions need withdrawals.approve', function () {
    [$user] = $this->fundedWithdrawalUser();
    $withdrawal = $this->withdrawals()->request($user, 'esewa', '9812345678', '5');

    $this->actingAs($this->payoutStaff('moderator'))->post("/admin/payouts/{$withdrawal->id}/claim")->assertForbidden();

    expect($withdrawal->fresh()->status)->toBe(WithdrawalStatus::Pending);
});

test('the queue shows why a withdrawal is held and staff can clear the hold', function () {
    $staff = $this->payoutStaff();
    [$first] = $this->fundedWithdrawalUser();
    [$second] = $this->fundedWithdrawalUser();
    $this->withdrawals()->request($first, 'esewa', '9812345678', '5');
    $held = $this->withdrawals()->request($second, 'esewa', '9812345678', '5');

    $this->actingAs($staff)->get('/admin/payouts')
        ->assertInertia(fn ($page) => $page
            ->where('withdrawals.1.id', $held->id)
            ->where('withdrawals.1.heldForReview', true)
            ->where('withdrawals.1.reviewReason', 'This eSewa account is also used by 1 other Ellipzo account.'));

    $this->actingAs($staff)->from('/admin/payouts')
        ->post("/admin/payouts/{$held->id}/clear-review", ['note' => 'Same household, checked by phone'])
        ->assertSessionHasNoErrors();

    expect($held->fresh()->isHeldForReview())->toBeFalse();

    $this->actingAs($this->payoutStaff('moderator'))
        ->post("/admin/payouts/{$held->id}/clear-review", ['note' => 'Should not work'])
        ->assertForbidden();
});
