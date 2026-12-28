<?php

use App\Domain\Wallet\Enums\DepositErrorCode;
use App\Domain\Wallet\Enums\DepositMode;
use App\Domain\Wallet\Enums\DepositStatus;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Exceptions\DepositException;
use App\Domain\Wallet\Exceptions\LedgerInvariantViolationException;
use App\Domain\Wallet\Gateways\EsewaGateway;
use App\Domain\Wallet\Models\DepositRequest;
use App\Domain\Wallet\Models\LedgerTransaction;
use App\Domain\Wallet\Services\DepositMethodRegistry;
use App\Domain\Wallet\Services\DepositService;
use App\Domain\Wallet\Services\DepositWriteContext;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

const ESEWA_STATUS = 'https://uat.esewa.com.np/api/epay/transaction/status/*';
const KHALTI_INITIATE = 'https://dev.khalti.com/api/v2/epayment/initiate/';
const KHALTI_LOOKUP = 'https://dev.khalti.com/api/v2/epayment/lookup/';

function onlineError(Closure $action, DepositErrorCode $code): void
{
    try {
        $action();
    } catch (DepositException $exception) {
        expect($exception->reason)->toBe($code);

        return;
    }

    test()->fail("Expected the online deposit to be refused with [{$code->value}].");
}

function advertisingBalance(User $user): int
{
    $accounts = (new WalletAccountProvisioner)->provisionUserAccounts($user);

    return test()->balanceAtomic($accounts->advertisingAvailable);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function esewaStatus(DepositRequest $deposit, string $status = 'COMPLETE', array $overrides = []): array
{
    return [
        'product_code' => 'EPAYTEST',
        'transaction_uuid' => $deposit->external_reference,
        'total_amount' => $deposit->amount_minor / 100,
        'status' => $status,
        'ref_id' => null,
        'pid' => '1301040001194217-8MI83-Both',
        'scd' => 'EPAYTEST',
        'totalAmount' => $deposit->amount_minor / 100,
        'refId' => $status === 'COMPLETE' ? '0DAINTL' : null,
        ...$overrides,
    ];
}

function startEsewa(User $user, string $amount = '1335'): DepositRequest
{
    [$deposit] = app(DepositService::class)->startOnline($user, 'esewa', $amount);

    return $deposit;
}

function startKhalti(User $user, string $amount = '1335', string $pidx = 'bZQLD9wRVWo4CdESSfuSsB'): DepositRequest
{
    Http::fake([
        KHALTI_INITIATE => Http::response([
            'pidx' => $pidx,
            'payment_url' => "https://test-pay.khalti.com/?pidx={$pidx}",
            'expires_at' => now()->addMinutes(30)->toIso8601String(),
            'expires_in' => 1800,
        ]),
    ]);

    [$deposit] = app(DepositService::class)->startOnline($user, 'khalti', $amount);

    return $deposit;
}

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();
});

// ---------------------------------------------------------------------
// When online payment is offered
// ---------------------------------------------------------------------

test('the eSewa signature is HMAC-SHA256 of the signed fields, base64 encoded', function () {
    // eSewa's ePay v2 docs: message "total_amount=100,transaction_uuid=11-201-13,product_code=EPAYTEST",
    // signed with the UAT secret. (The sample signature printed in the docs
    // does not reproduce from the printed key, so this pins the algorithm.)
    expect(EsewaGateway::sign('total_amount=100,transaction_uuid=11-201-13,product_code=EPAYTEST', '8gBm/:&EnhH.1/q'))
        ->toBe('5DZywcrTKD0gia/rsSMcrRHmJl+4Tbol6S+lWgdJ94E=');
});

test('online payment is off until it is switched on for a method', function () {
    $this->configureDeposits();
    $registry = app(DepositMethodRegistry::class);

    expect($registry->acceptsOnline($registry->find('esewa')))->toBeFalse();

    $this->configureOnlineDeposits();

    expect($registry->acceptsOnline($registry->find('esewa')))->toBeTrue()
        ->and($registry->acceptsOnline($registry->find('khalti')))->toBeTrue();
});

test('online payment needs a rate to quote, gateway keys, and never a test gateway in production', function () {
    $this->configureDeposits();
    $this->configureOnlineDeposits();
    $registry = app(DepositMethodRegistry::class);

    Config::set('deposits.npr_per_usd', null);
    expect($registry->acceptsOnline($registry->find('esewa')))->toBeFalse();
    Config::set('deposits.npr_per_usd', '133.50');

    Config::set('deposits.gateways.khalti.secret_key', null);
    expect($registry->acceptsOnline($registry->find('khalti')))->toBeFalse();

    Config::set('deposits.gateways.esewa.environment', 'live');
    expect($registry->acceptsOnline($registry->find('esewa')))->toBeFalse('the published test merchant must not go live');

    Config::set('deposits.gateways.esewa.environment', 'test');
    app()->instance('env', 'production');
    expect($registry->acceptsOnline($registry->find('esewa')))->toBeFalse();
    app()->instance('env', 'testing');
});

// ---------------------------------------------------------------------
// Starting a payment
// ---------------------------------------------------------------------

test('starting an eSewa payment records a deposit awaiting payment and signs the form', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $ledgerBefore = LedgerTransaction::query()->count();

    [$deposit, $start] = $this->deposits()->startOnline($user, 'esewa', '1335');

    expect($deposit->status)->toBe(DepositStatus::AwaitingPayment)
        ->and($deposit->deposit_mode)->toBe(DepositMode::Automatic)
        ->and($deposit->external_reference)->toBe($deposit->id)
        ->and($deposit->amount_minor)->toBe(133_500)
        ->and($deposit->quoted_rate)->toBe('133.5000')
        ->and($deposit->payment_expires_at->isFuture())->toBeTrue()
        ->and(LedgerTransaction::query()->count())->toBe($ledgerBefore);

    expect($start->isForm())->toBeTrue()
        ->and($start->url)->toBe('https://rc-epay.esewa.com.np/api/epay/main/v2/form')
        ->and($start->fields['total_amount'])->toBe('1335')
        ->and($start->fields['transaction_uuid'])->toBe($deposit->id)
        ->and($start->fields['product_code'])->toBe('EPAYTEST')
        ->and($start->fields['success_url'])->toBe(route('deposits.online.return', [$deposit->id, 'success']))
        ->and($start->fields['failure_url'])->toBe(route('deposits.online.return', [$deposit->id, 'failure']))
        ->and($start->fields['signature'])->toBe(EsewaGateway::sign("total_amount=1335,transaction_uuid={$deposit->id},product_code=EPAYTEST", '8gBm/:&EnhH.1/q'));
});

test('online amounts must be whole rupees inside the limits', function (string $amount, DepositErrorCode $code) {
    $user = $this->depositor();
    $this->configureOnlineDeposits();

    onlineError(fn () => $this->deposits()->startOnline($user, 'esewa', $amount), $code);

    expect(DepositRequest::query()->count())->toBe(0);
})->with([
    'paisa' => ['1335.50', DepositErrorCode::WholeRupeesOnly],
    'below minimum' => ['499', DepositErrorCode::BelowMinimum],
    'above maximum' => ['100001', DepositErrorCode::AboveMaximum],
    'not a number' => ['lots', DepositErrorCode::InvalidAmount],
]);

test('a method without online payment switched on cannot start one', function () {
    $user = $this->depositor();

    onlineError(fn () => $this->deposits()->startOnline($user, 'esewa', '1335'), DepositErrorCode::UnknownMethod);
});

test('payments waiting at the gateway count towards the open deposit limit', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    Config::set('deposits.limits.max_open_per_user', 2);

    startEsewa($user);
    startEsewa($user);

    onlineError(fn () => $this->deposits()->startOnline($user, 'esewa', '1335'), DepositErrorCode::TooManyOpen);
});

test('starting a Khalti payment sends paisa and our order id, and keeps the pidx', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();

    Http::fake([
        KHALTI_INITIATE => Http::response([
            'pidx' => 'bZQLD9wRVWo4CdESSfuSsB',
            'payment_url' => 'https://test-pay.khalti.com/?pidx=bZQLD9wRVWo4CdESSfuSsB',
            'expires_at' => now()->addMinutes(30)->toIso8601String(),
            'expires_in' => 1800,
        ]),
    ]);

    [$deposit, $start] = $this->deposits()->startOnline($user, 'khalti', '1335');

    expect($start->isForm())->toBeFalse()
        ->and($start->url)->toBe('https://test-pay.khalti.com/?pidx=bZQLD9wRVWo4CdESSfuSsB')
        ->and($deposit->fresh()->gateway_token)->toBe('bZQLD9wRVWo4CdESSfuSsB');

    Http::assertSent(fn (Request $request) => $request->url() === KHALTI_INITIATE
        && $request->hasHeader('Authorization', 'Key test_sandbox_key')
        && $request['amount'] === 133_500
        && $request['purchase_order_id'] === $deposit->id
        && $request['return_url'] === route('deposits.online.return', [$deposit->id, 'success']));
});

test('when Khalti refuses to start, the deposit fails and nothing is charged', function (mixed $response) {
    $user = $this->depositor();
    $this->configureOnlineDeposits();

    Http::fake([KHALTI_INITIATE => $response]);

    onlineError(fn () => $this->deposits()->startOnline($user, 'khalti', '1335'), DepositErrorCode::GatewayUnavailable);

    $deposit = DepositRequest::query()->sole();

    expect($deposit->status)->toBe(DepositStatus::Failed)
        ->and($deposit->failed_at)->not->toBeNull()
        ->and($deposit->credit_transaction_id)->toBeNull();
})->with([
    'error answer' => fn () => Http::response(['detail' => 'Invalid token.'], 401),
    'payment page off Khalti' => fn () => Http::response(['pidx' => 'abc123', 'payment_url' => 'https://evil.example.com/pay']),
    'network failure' => fn () => fn () => throw new ConnectionException('timed out'),
]);

// ---------------------------------------------------------------------
// Confirming a payment
// ---------------------------------------------------------------------

test('a payment eSewa confirms is credited once at the quoted rate', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $deposit = startEsewa($user);

    // The rate changes after the advertiser was quoted - they still get
    // what they were shown.
    Config::set('deposits.npr_per_usd', '150');
    Http::fake([ESEWA_STATUS => Http::response(esewaStatus($deposit))]);

    $checked = $this->deposits()->checkOnline($deposit);
    $again = $this->deposits()->checkOnline($checked->fresh());

    expect($checked->status)->toBe(DepositStatus::Approved)
        ->and($checked->gateway_transaction_id)->toBe('0DAINTL')
        ->and($checked->gateway_reference_key)->toBe('0DAINTL')
        ->and($checked->gateway_status)->toBe('COMPLETE')
        ->and($checked->received_amount_minor)->toBe(133_500)
        ->and($checked->exchange_rate)->toBe('133.5000')
        ->and($checked->exchange_rate_source)->toBe('quoted')
        ->and($checked->credited_amount_atomic)->toBe(10_000_000)
        ->and($checked->processed_by)->toBeNull()
        ->and($again->status)->toBe(DepositStatus::Approved)
        ->and(advertisingBalance($user))->toBe(10_000_000)
        ->and(LedgerTransaction::query()->where('type', LedgerTransactionType::DepositCredit->value)->count())->toBe(1);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://uat.esewa.com.np/api/epay/transaction/status/')
        && $request['product_code'] === 'EPAYTEST'
        && $request['total_amount'] === '1335'
        && $request['transaction_uuid'] === $deposit->id);
});

test('a payment Khalti confirms is credited, looked up by the pidx saved at start', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $deposit = startKhalti($user);

    Http::fake([KHALTI_LOOKUP => Http::response([
        'pidx' => 'bZQLD9wRVWo4CdESSfuSsB',
        'total_amount' => 133_500,
        'status' => 'Completed',
        'transaction_id' => 'GFq9PFS7b2iYvL8Lir9oXe',
        'fee' => 0,
        'refunded' => false,
    ])]);

    $checked = $this->deposits()->checkOnline($deposit->fresh());

    expect($checked->status)->toBe(DepositStatus::Approved)
        ->and($checked->gateway_transaction_id)->toBe('GFq9PFS7b2iYvL8Lir9oXe')
        ->and(advertisingBalance($user))->toBe(10_000_000);

    Http::assertSent(fn (Request $request) => $request->url() === KHALTI_LOOKUP && $request['pidx'] === 'bZQLD9wRVWo4CdESSfuSsB');
});

test('the return visit is never trusted: only the gateway\'s own answer credits', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $deposit = startEsewa($user);

    // A forged "success" payload in the return URL, while eSewa itself
    // says the payment is still pending.
    $forged = base64_encode(json_encode(esewaStatus($deposit) + ['signature' => 'forged']));
    Http::fake([ESEWA_STATUS => Http::response(esewaStatus($deposit, 'PENDING'))]);

    $this->get(route('deposits.online.return', [$deposit->id, 'success']).'?data='.$forged)
        ->assertRedirect(route('advertise.funds.index'))
        ->assertSessionHas('status', 'deposit-waiting');

    expect($deposit->fresh()->status)->toBe(DepositStatus::AwaitingPayment)
        ->and(advertisingBalance($user))->toBe(0);
});

test('the return visit credits a confirmed payment even without a session', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $deposit = startEsewa($user);
    Http::fake([ESEWA_STATUS => Http::response(esewaStatus($deposit))]);

    $this->get(route('deposits.online.return', [$deposit->id, 'success']))
        ->assertRedirect(route('advertise.funds.index'))
        ->assertSessionHas('status', 'deposit-paid');

    expect($deposit->fresh()->status)->toBe(DepositStatus::Approved);
});

test('a confirmed payment of a different amount goes to staff instead of being credited', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $deposit = startEsewa($user);
    Http::fake([ESEWA_STATUS => Http::response(esewaStatus($deposit, 'COMPLETE', ['totalAmount' => 100.0]))]);

    $checked = $this->deposits()->checkOnline($deposit);

    expect($checked->status)->toBe(DepositStatus::Pending)
        ->and($checked->review_reason)->toContain('NPR 100.00')
        ->and($checked->credit_transaction_id)->toBeNull()
        ->and(advertisingBalance($user))->toBe(0);
});

test('Khalti answers map to failed, waiting or staff review', function (int $httpStatus, string $status, bool $refunded, DepositStatus $expected) {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $deposit = startKhalti($user);

    Http::fake([KHALTI_LOOKUP => Http::response([
        'pidx' => 'bZQLD9wRVWo4CdESSfuSsB',
        'total_amount' => 133_500,
        'status' => $status,
        'transaction_id' => null,
        'fee' => 0,
        'refunded' => $refunded,
    ], $httpStatus)]);

    $checked = $this->deposits()->checkOnline($deposit->fresh());

    expect($checked->status)->toBe($expected)
        ->and($checked->gateway_status)->toBe($status)
        ->and($checked->credit_transaction_id)->toBeNull()
        ->and(advertisingBalance($user))->toBe(0);
})->with([
    'expired' => [400, 'Expired', false, DepositStatus::Failed],
    'cancelled by the advertiser' => [400, 'User canceled', false, DepositStatus::Failed],
    'still pending' => [200, 'Pending', false, DepositStatus::AwaitingPayment],
    'only initiated' => [200, 'Initiated', false, DepositStatus::AwaitingPayment],
    'refunded' => [200, 'Refunded', true, DepositStatus::Pending],
    'completed but refunded' => [200, 'Completed', true, DepositStatus::Pending],
]);

test('eSewa answers map to failed, waiting or staff review', function (string $status, bool $expired, DepositStatus $expected) {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $deposit = startEsewa($user);

    if ($expired) {
        $this->travel(61)->minutes();
    }

    Http::fake([ESEWA_STATUS => Http::response(esewaStatus($deposit, $status))]);

    expect($this->deposits()->checkOnline($deposit)->status)->toBe($expected);
})->with([
    'not found while the page may still be open' => ['NOT_FOUND', false, DepositStatus::AwaitingPayment],
    'not found after the payment window' => ['NOT_FOUND', true, DepositStatus::Failed],
    'cancelled' => ['CANCELED', false, DepositStatus::Failed],
    'pending' => ['PENDING', false, DepositStatus::AwaitingPayment],
    'ambiguous' => ['AMBIGUOUS', false, DepositStatus::AwaitingPayment],
    'refunded' => ['FULL_REFUND', false, DepositStatus::Pending],
]);

test('an answer about another merchant is ignored', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $deposit = startEsewa($user);
    Http::fake([ESEWA_STATUS => Http::response(esewaStatus($deposit, 'COMPLETE', ['scd' => 'OTHERSHOP']))]);

    expect($this->deposits()->checkOnline($deposit)->status)->toBe(DepositStatus::AwaitingPayment)
        ->and(advertisingBalance($user))->toBe(0);
});

test('when the gateway cannot be reached the deposit waits, and goes to staff after the review window', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $deposit = startEsewa($user);
    Http::fake([ESEWA_STATUS => Http::response('Service is currently unavailable', 503)]);

    expect($this->deposits()->checkOnline($deposit)->status)->toBe(DepositStatus::AwaitingPayment);

    $this->travel(25)->hours();

    $checked = $this->deposits()->checkOnline($deposit->fresh());

    expect($checked->status)->toBe(DepositStatus::Pending)
        ->and($checked->review_reason)->toContain('24 hours')
        ->and($checked->gateway_check_count)->toBe(2);
});

test('a payment confirmed after it was marked failed is still credited', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $deposit = startEsewa($user);

    Http::fake([ESEWA_STATUS => Http::sequence()
        ->push(esewaStatus($deposit, 'CANCELED'))
        ->push(esewaStatus($deposit))]);

    expect($this->deposits()->checkOnline($deposit)->status)->toBe(DepositStatus::Failed);
    expect($this->deposits()->checkOnline($deposit->fresh())->status)->toBe(DepositStatus::Approved)
        ->and(advertisingBalance($user))->toBe(10_000_000);
});

// ---------------------------------------------------------------------
// One payment, one credit
// ---------------------------------------------------------------------

test('a gateway transaction already approved as a manual deposit is not credited again', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $staff = $this->depositStaff();

    $manual = $this->deposits()->request($user, 'esewa', '1335', '0DAINTL');
    $this->deposits()->claim($staff, $manual);
    $this->deposits()->approve($staff, $manual);

    $deposit = startEsewa($user);
    Http::fake([ESEWA_STATUS => Http::response(esewaStatus($deposit))]);

    $checked = $this->deposits()->checkOnline($deposit);

    expect($checked->status)->toBe(DepositStatus::Pending)
        ->and($checked->review_reason)->toContain('already used')
        ->and(advertisingBalance($user))->toBe(10_000_000);
});

test('a transaction credited online cannot be sent or approved again by hand', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $deposit = startEsewa($user);
    Http::fake([ESEWA_STATUS => Http::response(esewaStatus($deposit))]);
    $this->deposits()->checkOnline($deposit);

    onlineError(fn () => $this->deposits()->request($user, 'esewa', '1335', '0daintl'), DepositErrorCode::DuplicateReference);
});

test('a manual deposit cannot skip the staff claim', function () {
    $user = $this->depositor();
    $manual = $this->deposits()->request($user, 'esewa', '1335', 'ABC12345');

    expect(fn () => DepositWriteContext::run(function () use ($manual) {
        $manual->status = DepositStatus::Approved;
        $manual->save();
    }))->toThrow(LedgerInvariantViolationException::class);
});

// ---------------------------------------------------------------------
// Scheduled checks and staff
// ---------------------------------------------------------------------

test('the schedule checks waiting payments it has not asked about recently', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $first = startEsewa($user);
    $second = startEsewa($user);
    Http::fake([ESEWA_STATUS => Http::response(esewaStatus($first, 'PENDING'))]);

    $this->artisan('deposits:check-online')->expectsOutput('Online deposits checked: 2')->assertSuccessful();
    $this->artisan('deposits:check-online')->expectsOutput('Online deposits checked: 0')->assertSuccessful();

    $this->travel(6)->minutes();
    $this->artisan('deposits:check-online')->expectsOutput('Online deposits checked: 2')->assertSuccessful();

    expect($first->fresh()->gateway_check_count)->toBe(2)
        ->and($second->fresh()->gateway_check_count)->toBe(2);
});

test('staff can ask the gateway again and the payment is credited with them on record', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $staff = $this->depositStaff();
    $deposit = startEsewa($user);
    Http::fake([ESEWA_STATUS => Http::response(esewaStatus($deposit))]);

    $this->actingAs($staff)->post(route('admin.deposits.check', $deposit))->assertSessionHas('status', 'deposit-checked');

    expect($deposit->fresh()->status)->toBe(DepositStatus::Approved)
        ->and($deposit->fresh()->processed_by)->toBe($staff->id);
});

test('only deposits.approve staff can ask the gateway again', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $deposit = startEsewa($user);

    $this->actingAs($this->depositStaff('moderator'))->post(route('admin.deposits.check', $deposit))->assertForbidden();
});

test('staff approve an online payment handed to them at the rate the advertiser was quoted', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $staff = $this->depositStaff();
    $deposit = startEsewa($user);
    Http::fake([ESEWA_STATUS => Http::response(esewaStatus($deposit, 'COMPLETE', ['totalAmount' => 100.0]))]);
    $this->deposits()->checkOnline($deposit);

    Config::set('deposits.npr_per_usd', '150');
    $this->deposits()->claim($staff, $deposit->fresh());
    $approved = $this->deposits()->approve($staff, $deposit->fresh(), '1335');

    expect($approved->exchange_rate)->toBe('133.5000')
        ->and($approved->exchange_rate_source)->toBe('quoted')
        ->and(advertisingBalance($user))->toBe(10_000_000);
});

test('a payment still with the gateway cannot be rejected by staff', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $deposit = startEsewa($user);

    onlineError(fn () => $this->deposits()->reject($this->depositStaff(), $deposit, 'Not found.'), DepositErrorCode::InvalidState);
});

// ---------------------------------------------------------------------
// Pages
// ---------------------------------------------------------------------

test('the funds page offers online payment and the rate it will use', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();

    $this->actingAs($user)->get('/advertise/funds')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('methods.0.key', 'esewa')
            ->where('methods.0.online', true)
            ->where('methods.0.manual', true)
            ->where('quotedRate', '133.5000'));
});

test('paying with Khalti sends the browser to Khalti\'s page', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    Http::fake([KHALTI_INITIATE => Http::response([
        'pidx' => 'bZQLD9wRVWo4CdESSfuSsB',
        'payment_url' => 'https://test-pay.khalti.com/?pidx=bZQLD9wRVWo4CdESSfuSsB',
    ])]);

    $this->actingAs($user)
        ->withHeaders(['X-Inertia' => 'true'])
        ->post('/advertise/funds/online', ['method' => 'khalti', 'amount' => '1335'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'https://test-pay.khalti.com/?pidx=bZQLD9wRVWo4CdESSfuSsB');
});

test('paying with eSewa goes through our page that posts the signed form', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();

    $this->actingAs($user)
        ->withHeaders(['X-Inertia' => 'true'])
        ->post('/advertise/funds/online', ['method' => 'esewa', 'amount' => '1335'])
        ->assertStatus(409);
    $this->flushHeaders();

    $deposit = DepositRequest::query()->sole();

    $this->actingAs($user)->get(route('advertise.funds.pay', $deposit))
        ->assertOk()
        ->assertSee('action="https://rc-epay.esewa.com.np/api/epay/main/v2/form"', false)
        ->assertSee('name="transaction_uuid" value="'.$deposit->id.'"', false)
        ->assertSee('name="signature"', false);

    $this->actingAs(User::factory()->create())->get(route('advertise.funds.pay', $deposit))->assertNotFound();

    $this->travel(61)->minutes();
    $this->actingAs($user)->get(route('advertise.funds.pay', $deposit))
        ->assertRedirect(route('advertise.funds.index'));
});

test('the advertiser can ask again about their own online payment only', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $deposit = startEsewa($user);
    Http::fake([ESEWA_STATUS => Http::response(esewaStatus($deposit))]);

    $this->actingAs(User::factory()->create())->post(route('advertise.funds.check', $deposit))->assertNotFound();

    $this->actingAs($user)->post(route('advertise.funds.check', $deposit))
        ->assertRedirect(route('advertise.funds.index'))
        ->assertSessionHas('status', 'deposit-paid');
});

test('online payments add a waiting deposit to the history without a cancel button', function () {
    $user = $this->depositor();
    $this->configureOnlineDeposits();
    $deposit = startEsewa($user);

    $this->actingAs($user)->get('/advertise/funds')
        ->assertInertia(fn ($page) => $page
            ->where('deposits.0.id', $deposit->id)
            ->where('deposits.0.online', true)
            ->where('deposits.0.status', 'awaiting_payment')
            ->where('deposits.0.canCancel', false)
            ->where('deposits.0.canCheck', true)
            ->where('deposits.0.payUrl', route('advertise.funds.pay', $deposit)));
});
