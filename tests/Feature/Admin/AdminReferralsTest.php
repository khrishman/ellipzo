<?php

use App\Domain\Referral\Models\Referral;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    (new RolePermissionSeeder)->run();
});

function makeReferral(User $referrer, User $referred, array $overrides = []): Referral
{
    return Referral::query()->forceCreate([
        'referrer_id' => $referrer->id,
        'referred_id' => $referred->id,
        'commission_bps' => 500,
        'commission_ends_at' => now()->addDays(300),
        'commission_earned_atomic' => 0,
        ...$overrides,
    ]);
}

test('the referrals page needs users.view', function () {
    $moderator = User::factory()->create();
    $moderator->assignRole('moderator');

    $this->actingAs($moderator)->get('/admin/referrals')->assertForbidden();
});

test('administrators see totals, top referrers and every referral with its status', function () {
    $admin = User::factory()->create();
    $admin->assignRole('administrator');
    $referrer = User::factory()->create(['name' => 'Top Referrer']);
    $other = User::factory()->create();

    makeReferral($referrer, User::factory()->create(), ['commission_earned_atomic' => 1_500_000]);
    makeReferral($referrer, User::factory()->create(), ['commission_ends_at' => now()->subDay()]);
    makeReferral($other, User::factory()->create(), ['disqualified_at' => now(), 'disqualified_reason' => 'shared_payout_account']);

    $this->actingAs($admin)->get('/admin/referrals')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/referrals/index')
            ->where('totals.all', 3)
            ->where('totals.earning', 1)
            ->where('totals.ended', 1)
            ->where('totals.disqualified', 1)
            ->where('totals.commissionPaid.formatted', '1.50')
            ->where('topReferrers.0.id', $referrer->id)
            ->where('topReferrers.0.referredCount', 2)
            ->has('referrals', 3));

    $this->actingAs($admin)->get('/admin/referrals?status=disqualified')
        ->assertInertia(fn ($page) => $page->has('referrals', 1)->where('referrals.0.status', 'disqualified'));

    $this->actingAs($admin)->get('/admin/referrals?q=Top+Referrer')
        ->assertInertia(fn ($page) => $page->has('referrals', 2));
});
