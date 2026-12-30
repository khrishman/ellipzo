<?php

use App\Enums\AccountStatus;
use App\Models\AuditEvent;
use App\Models\User;
use App\Support\AccountStatusTransitioner;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    (new RolePermissionSeeder)->run();
});

test('the audit log needs audit.view', function () {
    $support = User::factory()->create();
    $support->assignRole('support-agent');

    $this->actingAs($support)->get('/admin/audit')->assertForbidden();
});

test('the audit log lists staff actions newest first and filters them', function () {
    $admin = User::factory()->create(['name' => 'Head Admin']);
    $admin->assignRole('administrator');
    $target = User::factory()->create(['name' => 'Target User']);

    $transitioner = app(AccountStatusTransitioner::class);
    $transitioner->transition($admin, $target, AccountStatus::Limited, 'First change for the log.');
    $this->travel(1)->minutes();
    $transitioner->transition($admin, $target, AccountStatus::Active, 'Second change for the log.');
    AuditEvent::record($admin, 'staff.role_changed', 'user', $target->id, ['role' => null], ['role' => 'moderator'], 'Role change for the log.');

    $this->actingAs($admin)->get('/admin/audit')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/audit/index')
            ->has('events', 3)
            ->where('events.0.action', 'staff.role_changed')
            ->where('events.0.target.name', 'Target User')
            ->where('events.0.actor.name', 'Head Admin')
            ->where('events.1.actionLabel', 'Account status changed')
            ->where('events.1.changes.0.before', 'limited')
            ->where('events.1.changes.0.after', 'active'));

    $this->actingAs($admin)->get('/admin/audit?action=account.status_changed')
        ->assertInertia(fn ($page) => $page->has('events', 2));

    $this->actingAs($admin)->get('/admin/audit?actor=nobody-matches')
        ->assertInertia(fn ($page) => $page->has('events', 0));

    // Unknown filter values are ignored rather than passed to the query.
    $this->actingAs($admin)->get('/admin/audit?action=drop+table&from=not-a-date')
        ->assertInertia(fn ($page) => $page->has('events', 3)->where('filters.action', '')->where('filters.from', ''));
});
