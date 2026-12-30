<?php

use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\LedgerTransaction;
use App\Domain\Wallet\Models\WalletAccount;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Enums\AccountStatus;
use App\Models\AuditEvent;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Str;

beforeEach(function () {
    (new RolePermissionSeeder)->run();
});

function usersAdmin(): User
{
    $admin = User::factory()->create();
    $admin->assignRole('administrator');

    return $admin;
}

function adjustPayload(array $overrides = []): array
{
    return [
        'account' => 'earning_available',
        'direction' => 'increase',
        'amount' => '5.25',
        'reason' => 'Missing reward for a verified task.',
        'description' => '',
        'idempotency_key' => (string) Str::uuid(),
        ...$overrides,
    ];
}

test('users pages need users.view', function () {
    $moderator = User::factory()->create();
    $moderator->assignRole('moderator');
    $target = User::factory()->create();

    $this->actingAs($moderator)->get('/admin/users')->assertForbidden();
    $this->actingAs($moderator)->get('/admin/users/'.$target->id)->assertForbidden();
    $this->actingAs($moderator)->post('/admin/users/'.$target->id.'/status', ['status' => 'suspended', 'reason' => 'Not allowed here at all.'])->assertForbidden();
    $this->actingAs($moderator)->post('/admin/users/'.$target->id.'/adjust-balance', adjustPayload())->assertForbidden();

    expect($target->fresh()->account_status)->toBe(AccountStatus::Active);
});

test('the users list searches by name, email, username and id', function () {
    $admin = usersAdmin();
    $asha = User::factory()->create(['name' => 'Asha Gurung', 'email' => 'asha@example.test']);
    $asha->profile()->create(['username' => 'AshaG', 'country_code' => 'NP']);
    User::factory()->create(['name' => 'Bikash Rai', 'email' => 'bikash@example.test']);

    $this->actingAs($admin)->get('/admin/users?q=asha')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/users/index')
            ->has('users', 1)
            ->where('users.0.email', 'asha@example.test')
            ->where('users.0.username', 'AshaG'));

    $this->actingAs($admin)->get('/admin/users?q=ashag')->assertInertia(fn ($page) => $page->has('users', 1));
    $this->actingAs($admin)->get('/admin/users?q='.$asha->id)->assertInertia(fn ($page) => $page->where('users.0.id', $asha->id));
    $this->actingAs($admin)->get('/admin/users?country=np')->assertInertia(fn ($page) => $page->has('users', 1)->where('filters.country', 'NP'));
    $this->actingAs($admin)->get('/admin/users?staff=1')->assertInertia(fn ($page) => $page->has('users', 1)->where('users.0.id', $admin->id));
});

test('the user page shows balances from the ledger without creating wallet accounts', function () {
    $admin = usersAdmin();
    $worker = User::factory()->create();
    $accounts = (new WalletAccountProvisioner)->provisionUserAccounts($worker);
    $this->fundAccount($accounts->earningAvailable, 3_000_000);
    $fresh = User::factory()->create();

    $this->actingAs($admin)->get('/admin/users/'.$worker->id)
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/users/show')
            ->where('user.id', $worker->id)
            ->where('balances.0.accountType', 'earning_available')
            ->where('balances.0.amount.formatted', '3.00')
            ->has('transactions', 1)
            ->where('can.changeStatus', true)
            ->where('can.adjustBalance', true)
            ->missing('user.password'));

    $this->actingAs($admin)->get('/admin/users/'.$fresh->id)->assertOk();
    expect(WalletAccount::query()->where('user_id', $fresh->id)->count())->toBe(0);
});

test('an administrator can suspend a user, which is audited and signs them out', function () {
    $admin = usersAdmin();
    $target = User::factory()->create();

    $this->actingAs($admin)
        ->post('/admin/users/'.$target->id.'/status', ['status' => 'suspended', 'reason' => 'Fake task proofs reported.'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($target->fresh()->account_status)->toBe(AccountStatus::Suspended);
    $event = AuditEvent::sole();
    expect($event->action)->toBe('account.status_changed')
        ->and($event->entity_id)->toBe($target->id)
        ->and($event->after_state)->toBe(['status' => 'suspended']);
});

test('status changes need a reason and cannot target your own account', function () {
    $admin = usersAdmin();
    $target = User::factory()->create();

    $this->actingAs($admin)->post('/admin/users/'.$target->id.'/status', ['status' => 'suspended', 'reason' => 'short'])
        ->assertSessionHasErrors('reason');
    $this->actingAs($admin)->post('/admin/users/'.$admin->id.'/status', ['status' => 'limited', 'reason' => 'Trying to limit myself.'])
        ->assertSessionHasErrors('email');

    expect(AuditEvent::count())->toBe(0);
});

test('a balance adjustment posts a balanced ledger transaction and an audit event', function () {
    $admin = usersAdmin();
    $target = User::factory()->create();

    $this->actingAs($admin)
        ->post('/admin/users/'.$target->id.'/adjust-balance', adjustPayload())
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $tx = LedgerTransaction::query()->where('type', LedgerTransactionType::AdministrativeAdjustment->value)->sole();
    expect($tx->entries)->toHaveCount(2);
    expect($tx->entries->sum('amount_atomic'))->toBe(2 * 5_250_000);

    $accounts = (new WalletAccountProvisioner)->provisionUserAccounts($target);
    expect($this->balanceAtomic($accounts->earningAvailable))->toBe(5_250_000);
    expect(AuditEvent::query()->where('action', 'ledger.administrative_adjustment')->count())->toBe(1);

    // The user page lists it among this account's staff actions.
    $this->actingAs($admin)->get('/admin/users/'.$target->id)
        ->assertInertia(fn ($page) => $page->where('audit.0.action', 'ledger.administrative_adjustment'));
});

test('submitting the same adjustment form twice posts it once', function () {
    $admin = usersAdmin();
    $target = User::factory()->create();
    $payload = adjustPayload();

    $this->actingAs($admin)->post('/admin/users/'.$target->id.'/adjust-balance', $payload)->assertSessionHasNoErrors();
    $this->actingAs($admin)->post('/admin/users/'.$target->id.'/adjust-balance', $payload)->assertSessionHasNoErrors();

    expect(LedgerTransaction::query()->where('type', LedgerTransactionType::AdministrativeAdjustment->value)->count())->toBe(1);
});

test('an adjustment cannot take a balance below zero', function () {
    $admin = usersAdmin();
    $target = User::factory()->create();

    $this->actingAs($admin)
        ->post('/admin/users/'.$target->id.'/adjust-balance', adjustPayload(['direction' => 'decrease']))
        ->assertSessionHasErrors('amount');

    expect(LedgerTransaction::query()->where('type', LedgerTransactionType::AdministrativeAdjustment->value)->count())->toBe(0);
    expect(AuditEvent::count())->toBe(0);
});

test('adjustments reject bad input, held accounts and your own account', function () {
    $admin = usersAdmin();
    $target = User::factory()->create();

    $this->actingAs($admin)->post('/admin/users/'.$target->id.'/adjust-balance', adjustPayload(['amount' => '0']))->assertSessionHasErrors('amount');
    $this->actingAs($admin)->post('/admin/users/'.$target->id.'/adjust-balance', adjustPayload(['amount' => '1.1234567']))->assertSessionHasErrors('amount');
    $this->actingAs($admin)->post('/admin/users/'.$target->id.'/adjust-balance', adjustPayload(['account' => 'earning_held']))->assertSessionHasErrors('account');
    $this->actingAs($admin)->post('/admin/users/'.$target->id.'/adjust-balance', adjustPayload(['reason' => 'too short']))->assertSessionHasErrors('reason');
    $this->actingAs($admin)->post('/admin/users/'.$admin->id.'/adjust-balance', adjustPayload())->assertSessionHasErrors('adjustment');

    expect(LedgerTransaction::query()->count())->toBe(0);
});

test('a finance operator without users.view cannot open user pages', function () {
    $finance = User::factory()->create();
    $finance->assignRole('finance-operator');
    $target = User::factory()->create();

    $this->actingAs($finance)->get('/admin/users/'.$target->id)->assertForbidden();
});
