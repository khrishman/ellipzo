<?php

use App\Domain\Admin\Models\SiteNotice;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Models\AuditEvent;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    (new RolePermissionSeeder)->run();
});

function staffWithRole(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

test('the exports page lists only what the staff member may download', function () {
    $this->actingAs(staffWithRole('finance-operator'))->get('/admin/exports')->assertInertia(fn ($page) => $page
        ->component('admin/exports/index')
        ->has('exports', 3)
        ->where('exports.0.type', 'ledger'));

    $this->actingAs(staffWithRole('moderator'))->get('/admin/exports')->assertInertia(fn ($page) => $page
        ->has('exports', 1)
        ->where('exports.0.type', 'campaigns'));

    $this->actingAs(User::factory()->create())->get('/admin/exports')->assertForbidden();
});

test('a download checks its own permission and is audited', function () {
    $moderator = staffWithRole('moderator');

    $this->actingAs($moderator)->get('/admin/exports/users')->assertForbidden();
    $this->actingAs($moderator)->get('/admin/exports/nothing')->assertNotFound();

    $admin = staffWithRole('administrator');
    User::factory()->create(['name' => '=HYPERLINK("http://evil")', 'email' => 'x@example.com']);

    $response = $this->actingAs($admin)->get('/admin/exports/users?from=2020-01-01');
    $response->assertOk();
    $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

    $csv = $response->streamedContent();
    expect($csv)->toStartWith('user_id,name,email,username,country,account_status,email_verified,created_at');
    expect($csv)->toContain("\"'=HYPERLINK(\"\"http://evil\"\")\"");
    expect($csv)->toContain('x@example.com');

    $event = AuditEvent::query()->where('action', 'export.downloaded')->sole();
    expect($event->actor_id)->toBe($admin->id);
    expect($event->after_state['export'])->toBe('users');
    expect($event->after_state['from'])->toBe('2020-01-01');
});

test('the date range limits the rows', function () {
    $admin = staffWithRole('administrator');
    User::factory()->create(['email' => 'old@example.com', 'created_at' => now()->subYear()]);

    $csv = $this->actingAs($admin)->get('/admin/exports/users?from='.now()->subDay()->toDateString())->streamedContent();

    expect($csv)->not->toContain('old@example.com');
    expect($csv)->toContain($admin->email);
});

test('staff post a site notice, users see it, and ending it hides it', function () {
    $admin = staffWithRole('administrator');
    $user = User::factory()->create();

    $this->actingAs(staffWithRole('moderator'))->post('/admin/notices', ['message' => 'Hi', 'tone' => 'info'])->assertForbidden();

    $this->actingAs($admin)->post('/admin/notices', ['message' => 'Payouts are slower this week.', 'tone' => 'warning'])
        ->assertSessionHasNoErrors();

    $notice = SiteNotice::sole();
    expect(AuditEvent::query()->where('action', 'site_notice.posted')->where('entity_id', $notice->id)->exists())->toBeTrue();

    $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
        ->where('siteNotice.message', 'Payouts are slower this week.')
        ->where('siteNotice.tone', 'warning'));

    $this->actingAs($admin)->post('/admin/notices/'.$notice->id.'/end')->assertRedirect();
    expect($notice->fresh()->isLive())->toBeFalse();

    $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page->where('siteNotice', null));
});

test('a scheduled notice waits for its start', function () {
    $admin = staffWithRole('administrator');

    $this->actingAs($admin)->post('/admin/notices', [
        'message' => 'Maintenance tonight.',
        'tone' => 'info',
        'starts_at' => now()->addHour()->toIso8601String(),
        'ends_at' => now()->addHours(3)->toIso8601String(),
    ])->assertSessionHasNoErrors();

    $this->actingAs($admin)->get('/admin/notices')->assertInertia(fn ($page) => $page
        ->where('notices.0.isLive', false)
        ->where('notices.0.isUpcoming', true));

    $this->actingAs($admin)->post('/admin/notices', ['message' => 'Bad dates', 'tone' => 'info', 'starts_at' => now()->addDays(2)->toIso8601String(), 'ends_at' => now()->addDay()->toIso8601String()])
        ->assertSessionHasErrors('ends_at');
});

test('every export runs and writes its header', function (string $type, string $header) {
    $csv = $this->actingAs(staffWithRole('administrator'))->get('/admin/exports/'.$type)->streamedContent();

    expect(strtok($csv, "\n"))->toBe($header);
})->with([
    ['campaigns', 'campaign_id,advertiser_id,title,status,reward_usd,fee_per_task_usd,fee_mode,slots,slots_claimed,approved,budget_usd,created_at,activated_at,finished_at'],
    ['ledger', 'transaction_id,created_at,type,business_reference,description,account_type,account_user_id,entry_type,amount_usd,related_type,related_id'],
    ['withdrawals', 'payout_id,user_id,method,network,amount_usd,fee_usd,status,external_reference,created_at,paid_at,rejected_at,cancelled_at'],
    ['deposits', 'deposit_id,user_id,method,mode,network,amount_minor,currency,status,credited_usd,external_reference,created_at,approved_at,rejected_at'],
]);

test('the ledger export has one row per entry with USD amounts', function () {
    $admin = staffWithRole('administrator');
    $user = User::factory()->create();
    $accounts = (new WalletAccountProvisioner)->provisionUserAccounts($user);
    $this->fundAccount($accounts->advertisingAvailable, 2_500_000);

    $csv = $this->actingAs($admin)->get('/admin/exports/ledger')->streamedContent();
    $lines = array_values(array_filter(explode("\n", $csv)));

    expect(count($lines))->toBe(3);
    expect($csv)->toContain('2.5');
});
