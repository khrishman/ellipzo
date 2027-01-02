<?php

use App\Domain\Risk\Enums\RiskFlagKind;
use App\Domain\Risk\Enums\RiskFlagStatus;
use App\Domain\Risk\Models\RiskFlag;
use App\Domain\Risk\Services\RiskFlagService;
use App\Domain\Wallet\Services\WithdrawalService;
use App\Models\AuditEvent;
use App\Models\User;

test('only staff with risk.review can open the Risk pages', function () {
    [$first] = $this->flaggedPair();
    $this->payoutStaff('moderator');
    $moderator = User::factory()->create();
    $moderator->assignRole('moderator');

    $this->actingAs($first)->get('/admin/risk')->assertForbidden();
    $this->actingAs($moderator)->get('/admin/risk')->assertForbidden();
    $this->actingAs($moderator)->get('/admin/risk/users/'.$first->id)->assertForbidden();

    foreach (['administrator', 'finance-operator'] as $role) {
        $staff = User::factory()->create();
        $staff->assignRole($role);

        $this->actingAs($staff)->get('/admin/risk')->assertOk()
            ->assertInertia(fn ($page) => $page->component('admin/risk/index')
                ->has('flags', 2)
                ->where('totals.open', 2)
                ->where('totals.holding', 2)
                ->where('totals.accounts', 2)
                ->where('checks.proxy', 'off'));
    }
});

test('the account page lists flags, linked accounts, signals and the paused withdrawal', function () {
    [$first, $second] = $this->flaggedPair();
    $admin = $this->payoutStaff('administrator');

    $this->actingAs($admin)->get('/admin/risk/users/'.$first->id)->assertOk()
        ->assertInertia(fn ($page) => $page->component('admin/risk/show')
            ->where('user.id', $first->id)
            ->has('flags', 1)
            ->where('flags.0.kindLabel', 'Shared device')
            ->where('linkedAccounts.0.id', $second->id)
            ->where('linkedAccounts.0.openFlags', 1)
            ->where('openWithdrawal.heldByFlags', true)
            ->where('can.review', true));
});

test('clearing the last pausing flag lets the withdrawal be paid, and is audited', function () {
    [$first, , $withdrawal] = $this->flaggedPair();
    $admin = $this->payoutStaff('administrator');
    $flag = RiskFlag::query()->where('user_id', $first->id)->sole();

    expect($withdrawal->isHeldForReview())->toBeTrue();

    $this->actingAs($admin)->post('/admin/risk/flags/'.$flag->id.'/clear', ['note' => 'Cousins, checked on a call'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'risk-flag-cleared');

    $flag->refresh();
    expect($flag->status)->toBe(RiskFlagStatus::Cleared)
        ->and($flag->open_key)->toBeNull()
        ->and($flag->reviewed_by)->toBe($admin->id)
        ->and($flag->review_note)->toBe('Cousins, checked on a call')
        ->and($withdrawal->fresh()->isHeldForReview())->toBeFalse();

    expect(AuditEvent::query()->where('action', 'risk_flag.cleared')->where('entity_id', $flag->id)->exists())->toBeTrue()
        ->and(AuditEvent::query()->where('action', 'withdrawal.review_cleared')->exists())->toBeTrue();

    $this->actingAs($admin)->get('/admin/audit')
        ->assertInertia(fn ($page) => $page->where('events.0.actionLabel', fn ($label) => in_array($label, ['Fraud flag cleared', 'Payout review cleared'], true)));
});

test('confirming a flag keeps the withdrawal paused', function () {
    [$first, , $withdrawal] = $this->flaggedPair();
    $admin = $this->payoutStaff('administrator');
    $flag = RiskFlag::query()->where('user_id', $first->id)->sole();

    $this->actingAs($admin)->post('/admin/risk/flags/'.$flag->id.'/confirm', ['note' => 'Same person, two accounts'])
        ->assertSessionHas('status', 'risk-flag-confirmed');

    expect($flag->fresh()->status)->toBe(RiskFlagStatus::Confirmed)
        ->and($withdrawal->fresh()->isHeldForReview())->toBeTrue();
});

test('a withdrawal paused by flags stays paused while another pausing flag is open', function () {
    [$first, $second, $withdrawal] = $this->flaggedPair();
    config(['risk.hold_withdrawals_for' => ['shared_device', 'proxy']]);
    $proxy = app(RiskFlagService::class)->raise($first, RiskFlagKind::Proxy, ['proxy_reason' => 'listed range', 'ip_address' => '192.0.2.1'], matchKeys: ['proxy:192.0.2.1']);
    $admin = $this->payoutStaff('administrator');
    $device = RiskFlag::query()->where('user_id', $first->id)->where('kind', 'shared_device')->sole();

    app(RiskFlagService::class)->clear($admin, $device, 'Checked');
    expect($withdrawal->fresh()->isHeldForReview())->toBeTrue();

    app(RiskFlagService::class)->clear($admin, $proxy, 'Office VPN');
    expect($withdrawal->fresh()->isHeldForReview())->toBeFalse();
});

test('the payout queue cannot lift a flag hold while flags are still open', function () {
    [, , $withdrawal] = $this->flaggedPair();
    $finance = $this->payoutStaff();

    $this->actingAs($finance)->post('/admin/payouts/'.$withdrawal->id.'/clear-review', ['note' => 'Looks fine'])
        ->assertSessionHasErrors(['withdrawal' => 'This account has fraud flags waiting for review. Clear or confirm them on the Risk page first.']);

    expect($withdrawal->fresh()->isHeldForReview())->toBeTrue();
});

test('staff cannot review their own flags, a note is required, and a flag is reviewed once', function () {
    $admin = $this->payoutStaff('administrator');
    $other = User::factory()->create();
    $own = app(RiskFlagService::class)->raise($admin, RiskFlagKind::SharedDevice, [], [$other->id], ['user:'.$other->id]);
    $theirs = app(RiskFlagService::class)->raise($other, RiskFlagKind::SharedDevice, [], [$admin->id], ['user:'.$admin->id]);

    $this->actingAs($admin)->post('/admin/risk/flags/'.$own->id.'/clear', ['note' => 'Fine'])
        ->assertSessionHasErrors(['flag' => 'You cannot review flags on your own account.']);

    $this->actingAs($admin)->post('/admin/risk/flags/'.$theirs->id.'/clear', ['note' => ''])
        ->assertSessionHasErrors('note');

    $this->actingAs($admin)->post('/admin/risk/flags/'.$theirs->id.'/clear', ['note' => 'Fine']);
    $this->actingAs($admin)->post('/admin/risk/flags/'.$theirs->id.'/confirm', ['note' => 'Again'])
        ->assertSessionHasErrors(['flag' => 'This flag has already been reviewed.']);
});

test('a shared payout number shows on the Risk page without changing its own hold', function () {
    [$first] = $this->fundedWithdrawalUser();
    [$second] = $this->fundedWithdrawalUser();
    $this->withdrawals()->request($first, 'esewa', '9812345678', '5');

    $withdrawal = $this->withdrawals()->request($second, 'esewa', '9812345678', '5');

    $flag = RiskFlag::query()->where('user_id', $second->id)->sole();
    expect($flag->kind)->toBe(RiskFlagKind::SharedPayoutAccount)
        ->and($flag->linkedUserIds())->toBe([$first->id])
        ->and($flag->holds_withdrawals)->toBeFalse()
        ->and($withdrawal->review_reason)->toBe('This eSewa account is also used by 1 other Ellipzo account.')
        ->and($withdrawal->review_reason)->not->toBe(WithdrawalService::ACCOUNT_REVIEW_REASON);
});

test('the admin user page links to the account\'s flags', function () {
    [$first] = $this->flaggedPair();
    $admin = $this->payoutStaff('administrator');

    $this->actingAs($admin)->get('/admin/users/'.$first->id)
        ->assertInertia(fn ($page) => $page->where('risk.openFlags', 1));
});
