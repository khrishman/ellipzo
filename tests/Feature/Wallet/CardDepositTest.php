<?php

use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Data\PostLedgerEntryCommand;
use App\Domain\Wallet\Data\PostLedgerTransactionCommand;
use App\Domain\Wallet\Enums\DepositErrorCode;
use App\Domain\Wallet\Enums\DepositReturnKind;
use App\Domain\Wallet\Enums\DepositReturnStatus;
use App\Domain\Wallet\Enums\DepositStatus;
use App\Domain\Wallet\Enums\LedgerEntryType;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Exceptions\DepositException;
use App\Domain\Wallet\Gateways\StripeCheckoutGateway;
use App\Domain\Wallet\Models\DepositRequest;
use App\Domain\Wallet\Models\DepositReturn;
use App\Domain\Wallet\Models\LedgerTransaction;
use App\Domain\Wallet\Services\DepositMethodRegistry;
use App\Domain\Wallet\Services\DepositReturnService;
use App\Domain\Wallet\Services\LedgerPostingEngine;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;

const STRIPE_SESSIONS = 'https://api.stripe.com/v1/checkout/sessions';
const STRIPE_WEBHOOK_SECRET = 'whsec_testsecret';

function expectCardRefused(Closure $action, DepositErrorCode $code): void
{
    try {
        $action();
    } catch (DepositException $exception) {
        expect($exception->reason)->toBe($code);

        return;
    }

    test()->fail("Expected the deposit to be refused with [{$code->value}].");
}

function configureStripe(string $key = 'sk_test_abcdefghij1234567890'): void
{
    Config::set('deposits.methods.card.online', true);
    Config::set('deposits.gateways.stripe.secret_key', $key);
    Config::set('deposits.gateways.stripe.webhook_secret', STRIPE_WEBHOOK_SECRET);
}

function cardDepositor(string $country = 'US'): User
{
    return test()->depositor($country);
}

function cardBalance(User $user): int
{
    $accounts = (new WalletAccountProvisioner)->provisionUserAccounts($user);

    return test()->balanceAtomic($accounts->advertisingAvailable);
}

function startCardDeposit(User $user, string $amount = '50', string $sessionId = 'cs_test_a1b2c3d4'): DepositRequest
{
    Http::fake(function ($request) use ($sessionId) {
        if ($request->method() === 'POST' && $request->url() === STRIPE_SESSIONS) {
            return Http::response([
                'id' => $sessionId,
                'object' => 'checkout.session',
                'url' => 'https://checkout.stripe.com/c/pay/'.$sessionId,
                'client_reference_id' => $request['client_reference_id'],
                'status' => 'open',
                'payment_status' => 'unpaid',
            ]);
        }

        return null;
    });

    [$deposit] = test()->deposits()->startOnline($user, 'card', $amount);

    return $deposit->fresh();
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function stripeSession(DepositRequest $deposit, string $status = 'complete', string $paymentStatus = 'paid', array $overrides = []): array
{
    return [
        'id' => $deposit->gateway_token,
        'object' => 'checkout.session',
        'client_reference_id' => $deposit->id,
        'status' => $status,
        'payment_status' => $paymentStatus,
        'amount_total' => $deposit->amount_minor,
        'currency' => 'usd',
        'payment_intent' => $status === 'complete' ? 'pi_3TestIntent123' : null,
        ...$overrides,
    ];
}

function paidCardDeposit(User $user, string $amount = '50'): DepositRequest
{
    $deposit = startCardDeposit($user, $amount);

    Http::fake([STRIPE_SESSIONS.'/*' => Http::response(stripeSession($deposit))]);

    return test()->deposits()->checkOnline($deposit)->fresh();
}

/**
 * @param  list<array<string, mixed>>  $refunds
 * @param  list<array<string, mixed>>  $disputes
 */
function fakeStripeReturns(array $refunds = [], array $disputes = []): void
{
    // Http::fake keeps the first stub that matches, so the answer lives in
    // one place that later calls update.
    $GLOBALS['stripeReturnsAnswer'] = ['refunds' => $refunds, 'disputes' => $disputes];

    Http::fake([
        'https://api.stripe.com/v1/refunds*' => fn () => Http::response(['object' => 'list', 'data' => $GLOBALS['stripeReturnsAnswer']['refunds'], 'has_more' => false]),
        'https://api.stripe.com/v1/disputes*' => fn () => Http::response(['object' => 'list', 'data' => $GLOBALS['stripeReturnsAnswer']['disputes'], 'has_more' => false]),
    ]);
}

/**
 * @return array<string, mixed>
 */
function stripeRefund(string $id, int $cents, string $status = 'succeeded'): array
{
    return ['id' => $id, 'object' => 'refund', 'amount' => $cents, 'currency' => 'usd', 'status' => $status, 'payment_intent' => 'pi_3TestIntent123'];
}

/**
 * @return array<string, mixed>
 */
function stripeDispute(string $id, int $cents, string $status): array
{
    return ['id' => $id, 'object' => 'dispute', 'amount' => $cents, 'currency' => 'usd', 'status' => $status, 'payment_intent' => 'pi_3TestIntent123'];
}

function spendAdvertising(User $user, int $atomic): void
{
    $accounts = (new WalletAccountProvisioner)->provisionUserAccounts($user);

    app(LedgerPostingEngine::class)->post(new PostLedgerTransactionCommand(
        type: LedgerTransactionType::FundReservation,
        businessReference: 'fund_reservation:test-'.uniqid(),
        correlationId: (string) str()->uuid(),
        description: 'Test campaign budget',
        actor: null,
        relatedEntityType: null,
        relatedEntityId: null,
        entries: [
            new PostLedgerEntryCommand($accounts->advertisingAvailable->id, LedgerEntryType::Debit, Money::fromAtomic($atomic, Currency::USD)),
            new PostLedgerEntryCommand($accounts->advertisingReserved->id, LedgerEntryType::Credit, Money::fromAtomic($atomic, Currency::USD)),
        ],
    ));
}

function signStripe(string $payload, ?int $time = null, string $secret = STRIPE_WEBHOOK_SECRET): string
{
    $time ??= time();

    return 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$payload, $secret);
}

// ---------------------------------------------------------------------
// Offering card payments
// ---------------------------------------------------------------------

it('leaves card payments off until they are switched on and a Stripe key is set', function () {
    cardDepositor();
    $registry = app(DepositMethodRegistry::class);
    $card = $registry->find('card');

    expect($card->card)->toBeTrue()
        ->and($card->acceptsManual())->toBeFalse()
        ->and($registry->acceptsOnline($card))->toBeFalse();

    Config::set('deposits.methods.card.online', true);
    expect($registry->acceptsOnline($registry->find('card')))->toBeFalse();

    configureStripe();
    expect($registry->acceptsOnline($registry->find('card')))->toBeTrue();

    Config::set('deposits.gateways.stripe.secret_key', 'pk_live_notasecretkey123');
    expect($registry->acceptsOnline($registry->find('card')))->toBeFalse();
});

it('never uses a Stripe test key on a production server', function () {
    configureStripe();
    app()->detectEnvironment(fn () => 'production');

    expect(app(StripeCheckoutGateway::class)->isReady())->toBeFalse();

    Config::set('deposits.gateways.stripe.secret_key', 'sk_live_abcdefghij1234567890');
    expect(app(StripeCheckoutGateway::class)->isReady())->toBeTrue();
});

it('refuses a card method that is not online-only USD with a refundable gateway', function () {
    Config::set('deposits.methods.card.manual', true);

    expect(fn () => app(DepositMethodRegistry::class)->find('card'))->toThrow(InvalidArgumentException::class);
});

it('opens a Stripe Checkout Session for the deposit in USD cents, once per deposit', function () {
    $user = cardDepositor();
    configureStripe();

    $deposit = startCardDeposit($user, '50.25');

    expect($deposit->status)->toBe(DepositStatus::AwaitingPayment)
        ->and($deposit->currency)->toBe('USD')
        ->and($deposit->amount_minor)->toBe(5025)
        ->and($deposit->gateway_token)->toBe('cs_test_a1b2c3d4')
        ->and($deposit->quoted_rate)->toBe('1.0000');

    Http::assertSent(function ($request) use ($deposit) {
        return $request->url() === STRIPE_SESSIONS
            && $request->hasHeader('Authorization', 'Bearer sk_test_abcdefghij1234567890')
            && $request->hasHeader('Idempotency-Key', 'ellipzo-deposit-'.$deposit->id)
            && $request['mode'] === 'payment'
            && $request['client_reference_id'] === $deposit->id
            && (int) $request['line_items'][0]['price_data']['unit_amount'] === 5025
            && $request['line_items'][0]['price_data']['currency'] === 'usd'
            && str_contains($request['success_url'], '/payments/deposits/'.$deposit->id.'/success');
    });
});

it('uses the card limits in USD', function () {
    $user = cardDepositor();
    configureStripe();

    expectCardRefused(fn () => test()->deposits()->startOnline($user, 'card', '19.99'), DepositErrorCode::BelowMinimum);
    expectCardRefused(fn () => test()->deposits()->startOnline($user, 'card', '2000.01'), DepositErrorCode::AboveMaximum);
});

it('marks the deposit failed and charges nothing when Stripe refuses to start', function () {
    $user = cardDepositor();
    configureStripe();
    Http::fake([STRIPE_SESSIONS => Http::response(['error' => ['message' => 'bad']], 400)]);

    expectCardRefused(fn () => test()->deposits()->startOnline($user, 'card', '50'), DepositErrorCode::GatewayUnavailable);

    expect(DepositRequest::query()->sole()->status)->toBe(DepositStatus::Failed);
});

it('sends the advertiser to the Stripe page from the Funds form', function () {
    $user = cardDepositor();
    configureStripe();
    Http::fake([STRIPE_SESSIONS => fn ($request) => Http::response([
        'id' => 'cs_test_form1',
        'url' => 'https://checkout.stripe.com/c/pay/cs_test_form1',
        'client_reference_id' => $request['client_reference_id'],
    ])]);

    $this->actingAs($user)
        ->post('/advertise/funds/online', ['method' => 'card', 'amount' => '40'], ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'https://checkout.stripe.com/c/pay/cs_test_form1');
});

// ---------------------------------------------------------------------
// Confirming the payment
// ---------------------------------------------------------------------

it('credits a paid Checkout Session exactly once, one USD per dollar', function () {
    $user = cardDepositor();
    configureStripe();
    $deposit = startCardDeposit($user, '50');

    Http::fake([STRIPE_SESSIONS.'/*' => Http::sequence()
        ->push(stripeSession($deposit, 'open', 'unpaid'))
        ->push(stripeSession($deposit))
        ->push(stripeSession($deposit))]);

    expect(test()->deposits()->checkOnline($deposit)->status)->toBe(DepositStatus::AwaitingPayment);

    $paid = test()->deposits()->checkOnline($deposit->fresh());
    $again = test()->deposits()->checkOnline($paid->fresh());

    expect($paid->status)->toBe(DepositStatus::Approved)
        ->and($paid->gateway_transaction_id)->toBe('pi_3TestIntent123')
        ->and($paid->exchange_rate_source)->toBe('pegged')
        ->and($paid->credited_amount_atomic)->toBe(50_000_000)
        ->and($again->status)->toBe(DepositStatus::Approved)
        ->and(cardBalance($user))->toBe(50_000_000)
        ->and(LedgerTransaction::query()->where('type', LedgerTransactionType::DepositCredit->value)->count())->toBe(1);

    Http::assertSent(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '/checkout/sessions/cs_test_a1b2c3d4'));
});

it('handles open, expired, unclear and mismatched Stripe answers safely', function (string $status, string $paymentStatus, array $overrides, DepositStatus $expected) {
    $user = cardDepositor();
    configureStripe();
    $deposit = startCardDeposit($user, '50');

    Http::fake([STRIPE_SESSIONS.'/*' => Http::response(stripeSession($deposit, $status, $paymentStatus, $overrides))]);

    expect(test()->deposits()->checkOnline($deposit)->status)->toBe($expected)
        ->and(cardBalance($user))->toBe(0);
})->with([
    'still open' => ['open', 'unpaid', [], DepositStatus::AwaitingPayment],
    'bank debit settling' => ['complete', 'unpaid', [], DepositStatus::AwaitingPayment],
    'expired' => ['expired', 'unpaid', [], DepositStatus::Failed],
    'another amount' => ['complete', 'paid', ['amount_total' => 4000], DepositStatus::Pending],
    'another currency' => ['complete', 'paid', ['currency' => 'eur'], DepositStatus::Pending],
    'no payment needed' => ['complete', 'no_payment_required', [], DepositStatus::Pending],
    'another deposit' => ['complete', 'paid', ['client_reference_id' => 'someone-else'], DepositStatus::AwaitingPayment],
]);

// ---------------------------------------------------------------------
// Refunds and chargebacks
// ---------------------------------------------------------------------

it('takes a refund back from the advertising balance once', function () {
    $user = cardDepositor();
    configureStripe();
    $deposit = paidCardDeposit($user);

    fakeStripeReturns([stripeRefund('re_3Refund1', 2000), stripeRefund('re_3Pending', 500, 'pending')]);

    $service = app(DepositReturnService::class);
    expect($service->sync($deposit))->toBeTrue()
        ->and($service->sync($deposit))->toBeTrue();

    $return = DepositReturn::query()->sole();

    expect($return->kind)->toBe(DepositReturnKind::Refund)
        ->and($return->status)->toBe(DepositReturnStatus::Collected)
        ->and($return->amount_atomic)->toBe(20_000_000)
        ->and(cardBalance($user))->toBe(30_000_000)
        ->and(LedgerTransaction::query()->where('type', LedgerTransactionType::DepositReturn->value)->count())->toBe(1)
        ->and($service->blocksCardFor($user))->toBeFalse();
});

it('takes what it can when the money was spent, owes the rest and collects it later', function () {
    $user = cardDepositor();
    configureStripe();
    $deposit = paidCardDeposit($user);
    spendAdvertising($user, 45_000_000);

    fakeStripeReturns(disputes: [stripeDispute('dp_1Dispute', 5000, 'needs_response')]);
    app(DepositReturnService::class)->sync($deposit);

    $return = DepositReturn::query()->sole();

    expect($return->kind)->toBe(DepositReturnKind::Chargeback)
        ->and($return->status)->toBe(DepositReturnStatus::Outstanding)
        ->and($return->collected_atomic)->toBe(5_000_000)
        ->and($return->owedAtomic())->toBe(45_000_000)
        ->and(cardBalance($user))->toBe(0)
        ->and(app(DepositReturnService::class)->blocksCardFor($user))->toBeTrue();

    // The advertiser adds more money another way; the next pass collects.
    $accounts = (new WalletAccountProvisioner)->provisionUserAccounts($user);
    $clearing = (new WalletAccountProvisioner)->providerClearingAccount('deposit-esewa');
    app(LedgerPostingEngine::class)->post(new PostLedgerTransactionCommand(
        type: LedgerTransactionType::DepositCredit,
        businessReference: 'deposit_credit:test-topup',
        correlationId: (string) str()->uuid(),
        description: 'Test top-up',
        actor: null,
        relatedEntityType: null,
        relatedEntityId: null,
        entries: [
            new PostLedgerEntryCommand($clearing->id, LedgerEntryType::Debit, Money::fromAtomic(60_000_000, Currency::USD)),
            new PostLedgerEntryCommand($accounts->advertisingAvailable->id, LedgerEntryType::Credit, Money::fromAtomic(60_000_000, Currency::USD)),
        ],
    ));

    fakeStripeReturns(disputes: [stripeDispute('dp_1Dispute', 5000, 'needs_response')]);
    $this->artisan('deposits:collect-returns')->assertSuccessful();

    expect($return->fresh()->status)->toBe(DepositReturnStatus::Collected)
        ->and(cardBalance($user))->toBe(15_000_000)
        ->and(LedgerTransaction::query()->where('type', LedgerTransactionType::DepositReturn->value)->count())->toBe(2);

    // A chargeback keeps card payments closed even once it is paid back.
    expectCardRefused(fn () => test()->deposits()->startOnline($user, 'card', '50'), DepositErrorCode::CardPaymentsClosed);
});

it('gives the money back when the chargeback is won', function () {
    $user = cardDepositor();
    configureStripe();
    $deposit = paidCardDeposit($user);

    fakeStripeReturns(disputes: [stripeDispute('dp_1Won', 5000, 'under_review')]);
    app(DepositReturnService::class)->sync($deposit);
    expect(cardBalance($user))->toBe(0);

    fakeStripeReturns(disputes: [stripeDispute('dp_1Won', 5000, 'won')]);
    app(DepositReturnService::class)->sync($deposit);
    app(DepositReturnService::class)->sync($deposit);

    expect(DepositReturn::query()->sole()->status)->toBe(DepositReturnStatus::Restored)
        ->and(cardBalance($user))->toBe(50_000_000)
        ->and(LedgerTransaction::query()->where('type', LedgerTransactionType::DepositReturnRestore->value)->count())->toBe(1);
});

it('ignores dispute enquiries and never records more than was credited', function () {
    $user = cardDepositor();
    configureStripe();
    $deposit = paidCardDeposit($user);

    fakeStripeReturns(
        [stripeRefund('re_3Part', 3000), stripeRefund('re_3Rest', 3000)],
        [stripeDispute('dp_1Warn', 5000, 'warning_needs_response')],
    );
    app(DepositReturnService::class)->sync($deposit);

    expect((int) DepositReturn::query()->sum('amount_atomic'))->toBe(50_000_000)
        ->and(DepositReturn::query()->count())->toBe(2)
        ->and(cardBalance($user))->toBe(0);
});

it('changes nothing when Stripe cannot be asked', function () {
    $user = cardDepositor();
    configureStripe();
    $deposit = paidCardDeposit($user);

    Http::fake(['https://api.stripe.com/v1/*' => Http::response('down', 500)]);

    expect(app(DepositReturnService::class)->sync($deposit))->toBeFalse()
        ->and(DepositReturn::query()->count())->toBe(0)
        ->and(cardBalance($user))->toBe(50_000_000);
});

it('lets finance staff collect money still owed, and nobody else', function () {
    $user = cardDepositor();
    configureStripe();
    $deposit = paidCardDeposit($user);
    spendAdvertising($user, 50_000_000);

    fakeStripeReturns([stripeRefund('re_3Owed', 1000)]);
    app(DepositReturnService::class)->sync($deposit);
    $return = DepositReturn::query()->sole();

    $this->actingAs($user)->post("/admin/deposit-returns/{$return->id}/collect")->assertForbidden();

    $staff = test()->depositStaff();
    $this->actingAs($staff)->post("/admin/deposit-returns/{$return->id}/collect")->assertRedirect();
    expect($return->fresh()->status)->toBe(DepositReturnStatus::Outstanding);

    $this->actingAs($staff)->get('/admin/deposits?status=card_returns')
        ->assertInertia(fn ($page) => $page->component('admin/deposits/index')
            ->where('deposits.0.id', $deposit->id)
            ->where('deposits.0.returns.0.status', 'outstanding')
            ->where('owedOnCardReturns.formatted', '10.00'));
});

// ---------------------------------------------------------------------
// Webhook
// ---------------------------------------------------------------------

it('checks the deposit with Stripe when a signed webhook arrives, and trusts nothing in it', function () {
    $user = cardDepositor();
    configureStripe();
    $deposit = startCardDeposit($user, '50');

    Http::fake([STRIPE_SESSIONS.'/*' => Http::response(stripeSession($deposit))]);

    $payload = json_encode(['type' => 'checkout.session.completed', 'data' => ['object' => [
        'id' => $deposit->gateway_token,
        'client_reference_id' => $deposit->id,
        'amount_total' => 999_999,
    ]]]);

    $this->call('POST', '/payments/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => signStripe($payload), 'CONTENT_TYPE' => 'application/json'], $payload)
        ->assertOk();

    expect($deposit->fresh()->status)->toBe(DepositStatus::Approved)
        ->and(cardBalance($user))->toBe(50_000_000);
});

it('refuses unsigned, wrongly signed and stale webhooks', function (Closure $header) {
    $user = cardDepositor();
    configureStripe();
    $deposit = startCardDeposit($user, '50');
    Http::fake([STRIPE_SESSIONS.'/*' => Http::response(stripeSession($deposit))]);

    $payload = json_encode(['type' => 'checkout.session.completed', 'data' => ['object' => ['id' => $deposit->gateway_token, 'client_reference_id' => $deposit->id]]]);

    $this->call('POST', '/payments/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $header($payload), 'CONTENT_TYPE' => 'application/json'], $payload)
        ->assertStatus(400);

    expect($deposit->fresh()->status)->toBe(DepositStatus::AwaitingPayment);
})->with([
    'missing' => [fn (string $payload) => ''],
    'other secret' => [fn (string $payload) => signStripe($payload, secret: 'whsec_other')],
    'too old' => [fn (string $payload) => signStripe($payload, time() - 3600)],
]);

it('is switched off until the webhook secret is set', function () {
    Config::set('deposits.gateways.stripe.webhook_secret', null);

    $this->post('/payments/stripe/webhook', [])->assertNotFound();
});

it('syncs refunds and chargebacks when Stripe says a charge changed', function () {
    $user = cardDepositor();
    configureStripe();
    $deposit = paidCardDeposit($user);

    fakeStripeReturns([stripeRefund('re_3Hook', 1500)]);

    $payload = json_encode(['type' => 'charge.refunded', 'data' => ['object' => ['id' => 'ch_1', 'payment_intent' => 'pi_3TestIntent123']]]);

    $this->call('POST', '/payments/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => signStripe($payload), 'CONTENT_TYPE' => 'application/json'], $payload)
        ->assertOk();

    expect(cardBalance($user))->toBe(35_000_000)
        ->and(DepositReturn::query()->sole()->provider_reference)->toBe('re_3Hook');
});
