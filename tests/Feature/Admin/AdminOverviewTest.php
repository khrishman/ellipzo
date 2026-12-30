<?php

use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Enums\AccountStatus;
use App\Models\AuditEvent;
use App\Models\User;
use App\Support\AccountStatusTransitioner;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    (new RolePermissionSeeder)->run();
});

function overviewStaff(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

test('administrators see user counts, every queue, money totals and recent staff actions', function () {
    $admin = overviewStaff('administrator');
    User::factory()->count(2)->create();

    $this->actingAs($admin)->get('/admin')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/overview')
            ->where('users.total', 3)
            ->where('users.staff', 1)
            ->where('users.newLast7Days', 3)
            ->has('queues', 5)
            ->where('queues.0.key', 'campaigns')
            ->has('money.balances', 6)
            ->has('activity', 14)
            ->has('recentAudit')
            ->where('canViewUsers', true));
});

test('a moderator sees only their own queues and no money or audit blocks', function () {
    $moderator = overviewStaff('moderator');

    $this->actingAs($moderator)->get('/admin')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('queues', 2)
            ->where('queues.0.key', 'campaigns')
            ->where('queues.1.key', 'submissions')
            ->where('money', null)
            ->where('recentAudit', null)
            ->where('canViewUsers', false));
});

test('money totals are folded from the ledger, not stored balances', function () {
    $admin = overviewStaff('administrator');
    $worker = User::factory()->create();
    $accounts = (new WalletAccountProvisioner)->provisionUserAccounts($worker);
    $this->fundAccount($accounts->earningAvailable, 12_500_000);

    $this->actingAs($admin)->get('/admin')
        ->assertInertia(fn ($page) => $page
            ->where('money.balances.0.accountType', 'earning_available')
            ->where('money.balances.0.amount.formatted', '12.50'));
});

test('users by status reflect real account statuses', function () {
    $admin = overviewStaff('administrator');
    $target = User::factory()->create();
    app(AccountStatusTransitioner::class)->transition($admin, $target, AccountStatus::Suspended, 'Testing status counts.');

    $this->actingAs($admin)->get('/admin')
        ->assertInertia(fn ($page) => $page
            ->where('users.byStatus.2.status', 'suspended')
            ->where('users.byStatus.2.count', 1)
            ->where('recentAudit.0.action', 'account.status_changed')
            ->where('recentAudit.0.target.href', '/admin/users/'.$target->id));

    expect(AuditEvent::count())->toBe(1);
});
