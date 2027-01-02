<?php

use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Enums\WithdrawalErrorCode;
use App\Domain\Wallet\Enums\WithdrawalStatus;
use App\Domain\Wallet\Exceptions\WithdrawalException;
use App\Domain\Wallet\Models\LedgerTransaction;
use App\Domain\Wallet\Models\WithdrawalRequest;
use App\Domain\Wallet\Services\ProviderPayoutService;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;

const NP_PAYOUT_BASE = 'https://api-sandbox.nowpayments.io/v1/';

function payoutBase58(string $bytes): string
{
    $alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
    $digits = [0];

    foreach (str_split($bytes) as $byte) {
        $carry = ord($byte);

        for ($i = 0, $n = count($digits); $i < $n; $i++) {
            $carry += $digits[$i] << 8;
            $digits[$i] = $carry % 58;
            $carry = intdiv($carry, 58);
        }

        while ($carry > 0) {
            $digits[] = $carry % 58;
            $carry = intdiv($carry, 58);
        }
    }

    $out = '';

    for ($i = 0; $i < strlen($bytes) && $bytes[$i] === "\0"; $i++) {
        $out .= '1';
    }

    for ($i = count($digits) - 1; $i >= 0; $i--) {
        $out .= $alphabet[$digits[$i]];
    }

    return $out;
}

function payoutTronAddress(int $seed): string
{
    $payload = "\x41".substr(hash('sha256', 'payout-tron'.$seed, true), 0, 20);

    return payoutBase58($payload.substr(hash('sha256', hash('sha256', $payload, true), true), 0, 4));
}

function payoutHash(int $seed): string
{
    return hash('sha256', 'payout-hash'.$seed);
}

function configureNowPaymentsPayouts(): void
{
    Config::set('payouts.methods.usdt-trc20.provider', 'nowpayments');
    Config::set('payouts.providers.nowpayments.enabled', true);
    Config::set('payouts.providers.nowpayments.environment', 'sandbox');
    Config::set('payouts.providers.nowpayments.api_key', 'test-api-key');
    Config::set('payouts.providers.nowpayments.email', 'finance@example.test');
    Config::set('payouts.providers.nowpayments.password', 'test-password');
    Config::set('payouts.providers.nowpayments.ipn_secret', 'test-ipn-secret');
    Config::set('deposits.gateways.nowpayments.ipn_secret', 'test-ipn-secret');
}

/**
 * @return array{0: User, 1: WithdrawalRequest}
 */
function providerWithdrawal(string $amount = '20', int $seed = 1): array
{
    $user = test()->withdrawalEligibleUser('US');
    $accounts = (new WalletAccountProvisioner)->provisionUserAccounts($user);
    test()->fundAccount($accounts->earningAvailable, 50_000_000);

    return [$user, test()->withdrawals()->request($user, 'usdt-trc20', payoutTronAddress($seed), $amount)];
}

/**
 * NOWPayments answers: the batch is created with the ids Ellipzo sent,
 * and later status reads come from $GLOBALS['npPayoutStatus'].
 */
function fakeNowPaymentsPayouts(string $batchId = '5000000713', string $status = 'creating', int $verifyStatus = 200): void
{
    $GLOBALS['npPayoutStatus'] = $status;
    $GLOBALS['npPayoutItems'] = [];

    Http::fake(function ($request) use ($batchId, $verifyStatus) {
        $url = $request->url();

        if ($url === NP_PAYOUT_BASE.'auth') {
            return Http::response(['token' => 'jwt-token']);
        }

        if ($url === NP_PAYOUT_BASE.'payout' && $request->method() === 'POST') {
            $items = [];

            foreach ($request['withdrawals'] as $i => $w) {
                $items[] = [
                    'id' => (string) (6000000000 + $i),
                    'batch_withdrawal_id' => $batchId,
                    'address' => $w['address'],
                    'currency' => $w['currency'],
                    'amount' => (string) $w['amount'],
                    'unique_external_id' => $w['unique_external_id'],
                    'status' => 'CREATING',
                    'hash' => null,
                    'error' => null,
                ];
            }

            $GLOBALS['npPayoutItems'] = $items;

            return Http::response(['id' => $batchId, 'withdrawals' => $items]);
        }

        if (str_ends_with($url, '/verify')) {
            return Http::response($verifyStatus === 200 ? 'OK' : ['message' => 'Wrong code'], $verifyStatus);
        }

        if ($url === NP_PAYOUT_BASE.'payout/'.$batchId) {
            $items = array_map(fn ($item) => [
                ...$item,
                'status' => $GLOBALS['npPayoutStatus'],
                'hash' => $GLOBALS['npPayoutStatus'] === 'finished' ? payoutHash(9) : null,
                'error' => $GLOBALS['npPayoutStatus'] === 'rejected' ? 'Address not whitelisted' : null,
            ], $GLOBALS['npPayoutItems']);

            return Http::response(['id' => $batchId, 'withdrawals' => $items]);
        }

        if ($url === NP_PAYOUT_BASE.'balance') {
            return Http::response(['usdttrc20' => ['amount' => 120.5, 'pendingAmount' => 0]]);
        }

        return Http::response('not found', 404);
    });
}

function expectProviderRefused(Closure $action, WithdrawalErrorCode $code): void
{
    try {
        $action();
    } catch (WithdrawalException $exception) {
        expect($exception->reason)->toBe($code);

        return;
    }

    test()->fail("Expected the payout action to be refused with [{$code->value}].");
}

function providers(): ProviderPayoutService
{
    return app(ProviderPayoutService::class);
}

it('offers automatic payouts only once the provider is switched on and set up', function () {
    [, $withdrawal] = providerWithdrawal();
    $staff = test()->payoutStaff();

    expect(providers()->canSend($withdrawal, $staff))->toBeFalse();

    configureNowPaymentsPayouts();
    Config::set('payouts.providers.nowpayments.enabled', false);
    expect(providers()->canSend($withdrawal, $staff))->toBeFalse();

    Config::set('payouts.providers.nowpayments.enabled', true);
    expect(providers()->canSend($withdrawal, $staff))->toBeTrue();

    app()->detectEnvironment(fn () => 'production');
    expect(providers()->canSend($withdrawal, $staff))->toBeFalse();
});

it('sends a batch, waits for the 2FA code, then marks the payout paid from the provider answer', function () {
    configureNowPaymentsPayouts();
    fakeNowPaymentsPayouts();
    [$user, $withdrawal] = providerWithdrawal('20');
    $staff = test()->payoutStaff();

    $batch = providers()->send($staff, [$withdrawal->id]);
    $sent = $withdrawal->fresh();

    expect($batch)->toBe('5000000713')
        ->and($sent->status)->toBe(WithdrawalStatus::Processing)
        ->and($sent->claimed_by)->toBe($staff->id)
        ->and($sent->provider)->toBe('nowpayments')
        ->and($sent->provider_payout_id)->toBe('6000000000')
        ->and($sent->provider_verified_at)->toBeNull();

    Http::assertSent(fn ($request) => $request->url() === NP_PAYOUT_BASE.'payout'
        && $request->hasHeader('Authorization', 'Bearer jwt-token')
        && $request->hasHeader('x-api-key', 'test-api-key')
        && $request['withdrawals'][0]['currency'] === 'usdttrc20'
        && (float) $request['withdrawals'][0]['amount'] === 20.0
        && $request['withdrawals'][0]['unique_external_id'] === $withdrawal->id);

    // While it is with the provider, nobody can pay or reject it by hand.
    expectProviderRefused(fn () => test()->withdrawals()->markPaid($staff, $sent, payoutHash(1), '20'), WithdrawalErrorCode::WithProvider);
    expectProviderRefused(fn () => test()->withdrawals()->reject($staff, $sent, 'No'), WithdrawalErrorCode::WithProvider);

    expectProviderRefused(fn () => providers()->verify($staff, $batch, 'abc'), WithdrawalErrorCode::ProviderCodeRejected);
    providers()->verify($staff, $batch, '123456');
    expect($withdrawal->fresh()->provider_verified_at)->not->toBeNull();

    $GLOBALS['npPayoutStatus'] = 'sending';
    providers()->sync($batch);
    expect($withdrawal->fresh()->provider_status)->toBe('sending')
        ->and($withdrawal->fresh()->status)->toBe(WithdrawalStatus::Processing);

    $GLOBALS['npPayoutStatus'] = 'finished';
    providers()->sync($batch);
    providers()->sync($batch);
    $paid = $withdrawal->fresh();

    expect($paid->status)->toBe(WithdrawalStatus::Paid)
        ->and($paid->external_reference)->toBe(payoutHash(9))
        ->and($paid->processed_by)->toBe($staff->id)
        ->and($paid->payout_amount_minor)->toBe(20_000_000)
        ->and(LedgerTransaction::query()->where('type', LedgerTransactionType::WithdrawalSettlement->value)->count())->toBe(1);
});

it('never sends a request another staff member has claimed', function () {
    configureNowPaymentsPayouts();
    fakeNowPaymentsPayouts();
    [, $withdrawal] = providerWithdrawal();
    $staff = test()->payoutStaff();
    $other = test()->payoutStaff();

    test()->withdrawals()->claim($other, $withdrawal);

    expectProviderRefused(fn () => providers()->send($staff, [$withdrawal->id]), WithdrawalErrorCode::NothingToSend);
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/payout'));
});

it('gives a rejected payout back to the staff member to pay by hand', function () {
    configureNowPaymentsPayouts();
    fakeNowPaymentsPayouts();
    [, $withdrawal] = providerWithdrawal();
    $staff = test()->payoutStaff();

    $batch = providers()->send($staff, [$withdrawal->id]);
    providers()->verify($staff, $batch, '123456');

    $GLOBALS['npPayoutStatus'] = 'rejected';
    providers()->sync($batch);
    $back = $withdrawal->fresh();

    expect($back->status)->toBe(WithdrawalStatus::Processing)
        ->and($back->provider)->toBeNull()
        ->and($back->claimed_by)->toBe($staff->id)
        ->and($back->provider_error)->toContain('Address not whitelisted');

    $paid = test()->withdrawals()->markPaid($staff, $back, payoutHash(3), '20');
    expect($paid->status)->toBe(WithdrawalStatus::Paid);
});

it('keeps a failed payout with the provider until staff move it to manual', function () {
    configureNowPaymentsPayouts();
    fakeNowPaymentsPayouts();
    [, $withdrawal] = providerWithdrawal();
    $staff = test()->payoutStaff();

    $batch = providers()->send($staff, [$withdrawal->id]);
    providers()->verify($staff, $batch, '123456');

    $GLOBALS['npPayoutStatus'] = 'processing';
    providers()->sync($batch);
    expectProviderRefused(fn () => providers()->moveToManual($staff, $withdrawal->fresh()), WithdrawalErrorCode::ProviderStillSending);

    $GLOBALS['npPayoutStatus'] = 'failed';
    providers()->sync($batch);
    expect($withdrawal->fresh()->provider_status)->toBe('failed');

    $manual = providers()->moveToManual($staff, $withdrawal->fresh());
    expect($manual->provider)->toBeNull()
        ->and($manual->status)->toBe(WithdrawalStatus::Processing);
});

it('does not mark paid when the provider reports another amount or address', function () {
    configureNowPaymentsPayouts();
    fakeNowPaymentsPayouts();
    [, $withdrawal] = providerWithdrawal();
    $staff = test()->payoutStaff();

    $batch = providers()->send($staff, [$withdrawal->id]);
    providers()->verify($staff, $batch, '123456');

    $GLOBALS['npPayoutItems'][0]['amount'] = '25';
    $GLOBALS['npPayoutStatus'] = 'finished';
    providers()->sync($batch);

    expect($withdrawal->fresh()->status)->toBe(WithdrawalStatus::Processing)
        ->and($withdrawal->fresh()->provider_error)->toContain('does not match');
});

it('keeps requests when the provider answer is unclear, and gives them back once an unconfirmed batch is cancelled', function () {
    configureNowPaymentsPayouts();
    Http::fake([
        NP_PAYOUT_BASE.'auth' => Http::response(['token' => 'jwt-token']),
        NP_PAYOUT_BASE.'payout' => Http::response('gateway timeout', 504),
    ]);
    [, $withdrawal] = providerWithdrawal();
    $staff = test()->payoutStaff();

    expect(providers()->send($staff, [$withdrawal->id]))->toBeNull()
        ->and($withdrawal->fresh()->provider_status)->toBe('unconfirmed');

    expectProviderRefused(fn () => providers()->moveToManual($staff, $withdrawal->fresh()), WithdrawalErrorCode::ProviderStillSending);

    $this->travel(2)->hours();
    $this->artisan('payouts:check-provider')->assertSuccessful();

    expect($withdrawal->fresh()->provider)->toBeNull()
        ->and($withdrawal->fresh()->claimed_by)->toBe($staff->id);
});

it('leaves requests with staff when the provider refuses the batch outright', function () {
    configureNowPaymentsPayouts();
    Http::fake([
        NP_PAYOUT_BASE.'auth' => Http::response(['token' => 'jwt-token']),
        NP_PAYOUT_BASE.'payout' => Http::response(['message' => 'Not enough balance'], 400),
    ]);
    [, $withdrawal] = providerWithdrawal();
    $staff = test()->payoutStaff();

    expectProviderRefused(fn () => providers()->send($staff, [$withdrawal->id]), WithdrawalErrorCode::ProviderUnavailable);

    expect($withdrawal->fresh()->provider)->toBeNull()
        ->and($withdrawal->fresh()->status)->toBe(WithdrawalStatus::Processing)
        ->and(providers()->canSend($withdrawal->fresh(), $staff))->toBeTrue();
});

it('refuses a wrong 2FA code', function () {
    configureNowPaymentsPayouts();
    fakeNowPaymentsPayouts(verifyStatus: 400);
    [, $withdrawal] = providerWithdrawal();
    $staff = test()->payoutStaff();

    $batch = providers()->send($staff, [$withdrawal->id]);

    expectProviderRefused(fn () => providers()->verify($staff, $batch, '000000'), WithdrawalErrorCode::ProviderCodeRejected);
    expect($withdrawal->fresh()->provider_verified_at)->toBeNull();
});

it('checks the batch when a signed payout callback arrives', function () {
    configureNowPaymentsPayouts();
    fakeNowPaymentsPayouts();
    [, $withdrawal] = providerWithdrawal();
    $staff = test()->payoutStaff();
    $batch = providers()->send($staff, [$withdrawal->id]);
    providers()->verify($staff, $batch, '123456');
    $GLOBALS['npPayoutStatus'] = 'finished';

    $payload = ['id' => '6000000000', 'status' => 'FINISHED', 'hash' => 'forged'];
    ksort($payload);
    $signature = hash_hmac('sha512', json_encode($payload, JSON_UNESCAPED_SLASHES), 'test-ipn-secret');

    $this->postJson('/payments/nowpayments/payout-ipn', $payload, ['x-nowpayments-sig' => 'bad'])->assertStatus(401);
    expect($withdrawal->fresh()->status)->toBe(WithdrawalStatus::Processing);

    $this->postJson('/payments/nowpayments/payout-ipn', $payload, ['x-nowpayments-sig' => $signature])->assertOk();
    expect($withdrawal->fresh()->status)->toBe(WithdrawalStatus::Paid)
        ->and($withdrawal->fresh()->external_reference)->toBe(payoutHash(9));
});

it('lets finance staff send and confirm from the payout queue', function () {
    configureNowPaymentsPayouts();
    fakeNowPaymentsPayouts();
    [$user, $withdrawal] = providerWithdrawal();
    $staff = test()->payoutStaff();

    $this->actingAs($user)->post('/admin/payouts/provider/send', ['withdrawals' => [$withdrawal->id]])->assertForbidden();

    $this->actingAs($staff)->get('/admin/payouts')
        ->assertInertia(fn ($page) => $page->where('withdrawals.0.canSendToProvider', true)
            ->where('providerBalances.nowpayments.usdttrc20', '120.5'));

    $this->actingAs($staff)->post('/admin/payouts/provider/send', ['withdrawals' => [$withdrawal->id]])
        ->assertSessionHas('status', 'provider-batch-created');

    $this->actingAs($staff)->post('/admin/payouts/provider/confirm', ['batch' => '5000000713', 'code' => '123456'])
        ->assertSessionHas('status', 'provider-batch-confirmed');

    expect($withdrawal->fresh()->provider_verified_at)->not->toBeNull();
});
