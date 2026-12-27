<?php

use App\Domain\Wallet\Enums\DepositStatus;
use App\Domain\Wallet\Models\DepositRequest;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
});

test('a guest is sent to login', function () {
    $this->get('/advertise/funds')->assertRedirect(route('login', absolute: false));
});

test('a suspended user is sent to the restricted page', function () {
    $user = User::factory()->suspended()->create();

    $this->actingAs($user)->get('/advertise/funds')->assertRedirect(route('account.restricted', absolute: false));
});

test('the page shows balances, methods with their receiving account, and limits', function () {
    $user = $this->depositor();

    $this->actingAs($user)->get('/advertise/funds')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('advertise/funds/index')
            ->where('balances.available.formatted', '0.00')
            ->where('balances.reserved.formatted', '0.00')
            ->where('canRequest', true)
            ->where('blockedReason', null)
            ->has('methods', 2)
            ->where('methods.0.key', 'esewa')
            ->where('methods.0.account', '9800000001')
            ->where('methods.0.currency', 'NPR')
            ->where('limits.minimum', '500.00')
            ->where('limits.maxOpenPerUser', 3)
            ->has('deposits', 0));
});

test('an ineligible user sees why they cannot add funds', function () {
    $this->configureDeposits();
    $user = User::factory()->create();

    $this->actingAs($user)->get('/advertise/funds')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('canRequest', false)
            ->where('blockedReason', 'Your account is not eligible to add funds yet.'));
});

test('without a receiving account set up the page says funds are not set up yet', function () {
    $user = $this->depositor();
    Config::set('deposits.methods.esewa.account', null);
    Config::set('deposits.methods.khalti.account', null);

    $this->actingAs($user)->get('/advertise/funds')
        ->assertInertia(fn ($page) => $page
            ->has('methods', 0)
            ->where('canRequest', false)
            ->where('blockedReason', 'Adding funds is not set up yet. Please check back soon.'));
});

test('submitting the form creates a deposit request with its screenshot', function () {
    $user = $this->depositor();

    $this->actingAs($user)
        ->post('/advertise/funds/deposits', [
            'method' => 'khalti',
            'amount' => '2500',
            'reference' => 'KHT12345XY',
            'proof' => $this->pngProof(),
        ])
        ->assertRedirect(route('advertise.funds.index', absolute: false))
        ->assertSessionHasNoErrors();

    $deposit = DepositRequest::query()->sole();
    expect($deposit->user_id)->toBe($user->id)
        ->and($deposit->deposit_method)->toBe('khalti')
        ->and($deposit->amount_minor)->toBe(250_000)
        ->and($deposit->proof_path)->not->toBeNull();

    $this->actingAs($user)->get('/advertise/funds')
        ->assertInertia(fn ($page) => $page
            ->has('deposits', 1)
            ->where('deposits.0.amount', '2500.00')
            ->where('deposits.0.reference', 'KHT12345XY')
            ->where('deposits.0.status', 'pending')
            ->where('deposits.0.canCancel', true)
            ->missing('deposits.0.proofUrl')
            ->missing('deposits.0.proof_path'));
});

test('a refused request comes back as a field error', function () {
    $user = $this->depositor();
    $this->deposits()->request($user, 'esewa', '1000', 'ABC12345');

    $this->actingAs($user)->from('/advertise/funds')
        ->post('/advertise/funds/deposits', ['method' => 'esewa', 'amount' => '1000', 'reference' => 'abc12345'])
        ->assertRedirect('/advertise/funds')
        ->assertSessionHasErrors(['reference' => 'This transaction ID has already been used for a deposit.']);

    $this->actingAs($user)->from('/advertise/funds')
        ->post('/advertise/funds/deposits', ['method' => 'esewa', 'amount' => '100', 'reference' => 'ABC99999'])
        ->assertSessionHasErrors(['amount' => 'The amount is below the minimum deposit.']);
});

test('a file that is not an image is refused by the form', function () {
    $user = $this->depositor();

    $this->actingAs($user)->from('/advertise/funds')
        ->post('/advertise/funds/deposits', [
            'method' => 'esewa',
            'amount' => '1000',
            'reference' => 'ABC12345',
            'proof' => UploadedFile::fake()->createWithContent('proof.svg', '<svg></svg>'),
        ])
        ->assertSessionHasErrors('proof');

    expect(DepositRequest::query()->count())->toBe(0);
});

test('an advertiser can cancel a pending deposit but not someone else\'s', function () {
    $user = $this->depositor();
    $other = $this->depositor();
    $deposit = $this->deposits()->request($user, 'esewa', '1000', 'ABC12345');

    $this->actingAs($other)->post("/advertise/funds/deposits/{$deposit->id}/cancel")->assertNotFound();

    $this->actingAs($user)->post("/advertise/funds/deposits/{$deposit->id}/cancel")
        ->assertRedirect(route('advertise.funds.index', absolute: false));

    expect($deposit->fresh()->status)->toBe(DepositStatus::Cancelled);
});

test('an approved deposit shows what was added and at what rate', function () {
    $user = $this->depositor();
    $staff = $this->depositStaff();
    $deposit = $this->deposits()->request($user, 'esewa', '13350', 'ABC12345');
    $this->deposits()->claim($staff, $deposit);
    $this->deposits()->approve($staff, $deposit);

    $this->actingAs($user)->get('/advertise/funds')
        ->assertInertia(fn ($page) => $page
            ->where('balances.available.formatted', '100.00')
            ->where('deposits.0.status', 'approved')
            ->where('deposits.0.credited.formatted', '100.00')
            ->where('deposits.0.exchangeRate', '133.5000')
            ->where('deposits.0.receivedAmount', '13350.00')
            ->where('deposits.0.canCancel', false));
});
