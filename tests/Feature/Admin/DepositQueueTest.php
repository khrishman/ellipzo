<?php

use App\Domain\Wallet\Enums\DepositStatus;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
});

test('the deposit queue needs deposits.review', function () {
    $this->actingAs($this->depositStaff('moderator'))->get('/admin/deposits')->assertForbidden();
    $this->actingAs($this->depositor())->get('/admin/deposits')->assertForbidden();
});

test('finance staff see open deposits oldest first', function () {
    $staff = $this->depositStaff();
    $first = $this->depositor();
    $second = $this->depositor();
    $older = $this->deposits()->request($first, 'esewa', '1000', 'ABC12345', $this->pngProof());
    $this->travel(1)->minutes();
    $this->deposits()->request($second, 'khalti', '2500.50', 'KHT12345');

    $this->actingAs($staff)->get('/admin/deposits')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/deposits/index')
            ->where('filter', 'open')
            ->where('canProcess', true)
            ->where('defaultRate', '133.5000')
            ->has('deposits', 2)
            ->where('deposits.0.id', $older->id)
            ->where('deposits.0.reference', 'ABC12345')
            ->where('deposits.0.hasProof', true)
            ->where('deposits.0.proofUrl', route('admin.deposits.proof', $older))
            ->where('deposits.0.user.email', $first->email)
            ->where('deposits.1.amount', '2500.50')
            ->where('deposits.1.proofUrl', null)
            ->missing('deposits.0.proof_path'));
});

test('staff can claim, approve and reject from the queue', function () {
    $staff = $this->depositStaff();
    $approveUser = $this->depositor();
    $rejectUser = $this->depositor();
    $toApprove = $this->deposits()->request($approveUser, 'esewa', '13350', 'ABC12345');
    $toReject = $this->deposits()->request($rejectUser, 'esewa', '1000', 'ABC99999');

    $this->actingAs($staff)->from('/admin/deposits')->post("/admin/deposits/{$toApprove->id}/claim")
        ->assertRedirect('/admin/deposits')->assertSessionHasNoErrors();
    $this->actingAs($staff)->from('/admin/deposits')
        ->post("/admin/deposits/{$toApprove->id}/approve", ['received_amount' => '13350', 'exchange_rate' => '133.50'])
        ->assertSessionHasNoErrors();
    $this->actingAs($staff)->from('/admin/deposits')
        ->post("/admin/deposits/{$toReject->id}/reject", ['reason' => 'No such transaction in our eSewa wallet.'])
        ->assertSessionHasNoErrors();

    expect($toApprove->fresh()->status)->toBe(DepositStatus::Approved)
        ->and($toApprove->fresh()->credited_amount_atomic)->toBe(100_000_000)
        ->and($toReject->fresh()->status)->toBe(DepositStatus::Rejected);

    $this->actingAs($staff)->get('/admin/deposits?status=approved')
        ->assertInertia(fn ($page) => $page
            ->where('filter', 'approved')
            ->has('deposits', 1)
            ->where('deposits.0.credited.formatted', '100.00')
            ->where('deposits.0.rateSource', 'staff'));
});

test('refusals are shown as an error instead of failing the page', function () {
    $staff = $this->depositStaff();
    $deposit = $this->deposits()->request($this->depositor(), 'esewa', '1000', 'ABC12345');

    $this->actingAs($staff)->from('/admin/deposits')->post("/admin/deposits/{$deposit->id}/approve", [])
        ->assertRedirect('/admin/deposits')
        ->assertSessionHasErrors(['deposit' => 'This deposit can no longer be changed that way.']);
});

test('processing actions need deposits.approve', function () {
    $deposit = $this->deposits()->request($this->depositor(), 'esewa', '1000', 'ABC12345');

    $this->actingAs($this->depositStaff('moderator'))->post("/admin/deposits/{$deposit->id}/claim")->assertForbidden();
    $this->actingAs($this->depositStaff('support-agent'))->post("/admin/deposits/{$deposit->id}/approve")->assertForbidden();

    expect($deposit->fresh()->status)->toBe(DepositStatus::Pending);
});

test('the queue warns when a transaction ID was rejected before', function () {
    $staff = $this->depositStaff();
    $user = $this->depositor();
    $first = $this->deposits()->request($user, 'esewa', '1000', 'ABC12345');
    $this->deposits()->reject($staff, $first, 'No such transaction in our wallet.');
    $this->deposits()->request($user, 'esewa', '1000', 'abc12345');

    $this->actingAs($staff)->get('/admin/deposits')
        ->assertInertia(fn ($page) => $page
            ->has('deposits', 1)
            ->where('deposits.0.earlierRejections', 1));
});

test('staff can open a proof screenshot, everyone else cannot', function () {
    $staff = $this->depositStaff();
    $user = $this->depositor();
    $deposit = $this->deposits()->request($user, 'esewa', '1000', 'ABC12345', $this->pngProof());
    $withoutProof = $this->deposits()->request($user, 'esewa', '1000', 'ABC99999');

    $response = $this->actingAs($staff)->get("/admin/deposits/{$deposit->id}/proof");
    $response->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $this->actingAs($staff)->get("/admin/deposits/{$withoutProof->id}/proof")->assertNotFound();
    $this->actingAs($user)->get("/admin/deposits/{$deposit->id}/proof")->assertForbidden();
    $this->actingAs($this->depositStaff('moderator'))->get("/admin/deposits/{$deposit->id}/proof")->assertForbidden();
});
