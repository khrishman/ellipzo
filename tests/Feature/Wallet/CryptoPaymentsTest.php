<?php

use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Crypto\Base58;
use App\Domain\Wallet\Crypto\CryptoNetwork;
use App\Domain\Wallet\Data\PayoutMethod;
use App\Domain\Wallet\Data\UserWalletAccounts;
use App\Domain\Wallet\Enums\DepositErrorCode;
use App\Domain\Wallet\Enums\DepositStatus;
use App\Domain\Wallet\Enums\LedgerEntryType;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Enums\WithdrawalErrorCode;
use App\Domain\Wallet\Enums\WithdrawalStatus;
use App\Domain\Wallet\Exceptions\DepositException;
use App\Domain\Wallet\Exceptions\WithdrawalException;
use App\Domain\Wallet\Models\DepositRequest;
use App\Domain\Wallet\Models\LedgerTransaction;
use App\Domain\Wallet\Services\DepositMethodRegistry;
use App\Domain\Wallet\Services\PayoutMethodRegistry;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Domain\Wallet\Services\WithdrawalService;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const NOWPAYMENTS_CREATE = 'https://api-sandbox.nowpayments.io/v1/payment';
const NOWPAYMENTS_STATUS = 'https://api-sandbox.nowpayments.io/v1/payment/*';

// ---------------------------------------------------------------------
// Helpers: valid addresses and hashes built in the test, so nothing here
// depends on a real wallet.
// ---------------------------------------------------------------------

function cryptoBase58Encode(string $bytes): string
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

function tronAddress(int $seed): string
{
    $payload = "\x41".substr(hash('sha256', 'tron'.$seed, true), 0, 20);
    $checksum = substr(hash('sha256', hash('sha256', $payload, true), true), 0, 4);

    return cryptoBase58Encode($payload.$checksum);
}

function evmAddress(int $seed): string
{
    return '0x'.substr(hash('sha256', 'evm'.$seed), 0, 40);
}

function solanaAddress(int $seed): string
{
    return cryptoBase58Encode(hash('sha256', 'sol'.$seed, true));
}

function hexHash(int $seed): string
{
    return hash('sha256', 'tx'.$seed);
}

function solanaSignature(int $seed): string
{
    return cryptoBase58Encode(hash('sha512', 'sig'.$seed, true));
}

function expectWithdrawalRefused(Closure $action, WithdrawalErrorCode $code): void
{
    try {
        $action();
    } catch (WithdrawalException $exception) {
        expect($exception->reason)->toBe($code);

        return;
    }

    test()->fail("Expected the withdrawal to be refused with [{$code->value}].");
}

function expectDepositRefused(Closure $action, DepositErrorCode $code): void
{
    try {
        $action();
    } catch (DepositException $exception) {
        expect($exception->reason)->toBe($code);

        return;
    }

    test()->fail("Expected the deposit to be refused with [{$code->value}].");
}

function cryptoAdvertisingBalance(User $user): int
{
    $accounts = (new WalletAccountProvisioner)->provisionUserAccounts($user);

    return test()->balanceAtomic($accounts->advertisingAvailable);
}

function configureCryptoDeposits(): void
{
    Config::set('deposits.methods.usdt-trc20.account', tronAddress(900));
    Config::set('deposits.methods.usdt-bep20.account', evmAddress(900));
    Config::set('deposits.methods.usdc-sol.account', solanaAddress(900));
}

function configureNowPayments(string $ipnSecret = 'test-ipn-secret'): void
{
    Config::set('deposits.methods.usdt-trc20.online', true);
    Config::set('deposits.gateways.nowpayments.environment', 'sandbox');
    Config::set('deposits.gateways.nowpayments.api_key', 'test-api-key');
    Config::set('deposits.gateways.nowpayments.ipn_secret', $ipnSecret);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function nowPaymentsStatus(DepositRequest $deposit, string $status = 'finished', array $overrides = []): array
{
    return [
        'payment_id' => (int) $deposit->gateway_token,
        'payment_status' => $status,
        'pay_address' => $deposit->gateway_pay_address,
        'price_amount' => $deposit->amount_minor / 100,
        'price_currency' => 'usd',
        'pay_amount' => 25.12,
        'actually_paid' => $status === 'finished' ? 25.12 : 0,
        'pay_currency' => 'usdttrc20',
        'order_id' => $deposit->id,
        'payin_hash' => $status === 'finished' ? strtoupper(hexHash(77)) : null,
        ...$overrides,
    ];
}

function startNowPayments(User $user, string $amount = '25', int $paymentId = 5524759814): DepositRequest
{
    // The order id is only known once the deposit exists, so answer with
    // whatever order id the request carried.
    Http::fake(function ($request) use ($paymentId, $amount) {
        if ($request->method() === 'POST' && $request->url() === NOWPAYMENTS_CREATE) {
            return Http::response([
                'payment_id' => (string) $paymentId,
                'payment_status' => 'waiting',
                'pay_address' => tronAddress(555),
                'price_amount' => (float) $amount,
                'price_currency' => 'usd',
                'pay_amount' => 25.12,
                'pay_currency' => 'usdttrc20',
                'order_id' => $request['order_id'],
                'payin_extra_id' => null,
                'expiration_estimate_date' => now()->addMinutes(20)->toIso8601String(),
            ], 201);
        }

        return null;
    });

    [$deposit] = test()->deposits()->startOnline($user, 'usdt-trc20', $amount);

    return $deposit->fresh();
}

function signNowPayments(array $payload, string $secret = 'test-ipn-secret'): string
{
    ksort($payload);

    return hash_hmac('sha512', json_encode($payload, JSON_UNESCAPED_SLASHES), $secret);
}

// ---------------------------------------------------------------------
// Networks
// ---------------------------------------------------------------------

it('accepts real address formats and rejects bad checksums and wrong networks', function () {
    expect(CryptoNetwork::Trc20->normaliseAddress('TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t'))->toBe('TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t')
        ->and(CryptoNetwork::Trc20->normaliseAddress('TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6u'))->toBeNull()
        ->and(CryptoNetwork::Trc20->normaliseAddress(evmAddress(1)))->toBeNull()
        ->and(CryptoNetwork::Bep20->normaliseAddress('0x55d398326f99059fF775485246999027B3197955'))->toBe('0x55d398326f99059ff775485246999027b3197955')
        ->and(CryptoNetwork::Bep20->normaliseAddress('0x'.str_repeat('0', 40)))->toBeNull()
        ->and(CryptoNetwork::Bep20->normaliseAddress(tronAddress(1)))->toBeNull()
        ->and(CryptoNetwork::Solana->normaliseAddress('EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v'))->toBe('EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v')
        ->and(CryptoNetwork::Solana->normaliseAddress('0OIl'.str_repeat('a', 40)))->toBeNull()
        ->and(CryptoNetwork::Solana->normaliseAddress(evmAddress(1)))->toBeNull();

    foreach (range(1, 20) as $seed) {
        expect(CryptoNetwork::Trc20->normaliseAddress(tronAddress($seed)))->toBe(tronAddress($seed))
            ->and(CryptoNetwork::Solana->normaliseAddress(solanaAddress($seed)))->toBe(solanaAddress($seed))
            ->and(Base58::decode(solanaAddress($seed)))->toBe(hash('sha256', 'sol'.$seed, true));
    }
});

it('writes transaction hashes in one standard form per network', function () {
    $hex = hexHash(1);

    expect(CryptoNetwork::Trc20->normaliseTransactionHash(strtoupper($hex)))->toBe($hex)
        ->and(CryptoNetwork::Trc20->normaliseTransactionHash('0x'.$hex))->toBe($hex)
        ->and(CryptoNetwork::Bep20->normaliseTransactionHash($hex))->toBe('0x'.$hex)
        ->and(CryptoNetwork::Bep20->normaliseTransactionHash('0X'.strtoupper($hex)))->toBeNull()
        ->and(CryptoNetwork::Bep20->normaliseTransactionHash('0x'.strtoupper($hex)))->toBe('0x'.$hex)
        ->and(CryptoNetwork::Trc20->normaliseTransactionHash(substr($hex, 1)))->toBeNull()
        ->and(CryptoNetwork::Solana->normaliseTransactionHash(solanaSignature(1)))->toBe(solanaSignature(1))
        ->and(CryptoNetwork::Solana->normaliseTransactionHash($hex))->toBeNull()
        ->and(CryptoNetwork::Bep20->explorerTransactionUrl($hex))->toBe('https://bscscan.com/tx/0x'.$hex)
        ->and(CryptoNetwork::Trc20->explorerTransactionUrl('javascript:alert(1)'))->toBeNull();
});

it('rejects a crypto method with a bad receiving address in config', function () {
    Config::set('deposits.methods.usdt-trc20.account', evmAddress(1));

    app(DepositMethodRegistry::class)->all();
})->throws(InvalidArgumentException::class);

it('offers eSewa and Khalti only in Nepal and crypto everywhere else by default', function () {
    $payouts = app(PayoutMethodRegistry::class);

    expect(array_keys($payouts->availableIn('NP')))->toBe(['esewa', 'khalti'])
        ->and(array_keys($payouts->availableIn('US')))->toBe(['usdt-trc20', 'usdt-bep20', 'usdc-sol'])
        ->and($payouts->availableIn(null))->toBe([]);

    Config::set('payouts.methods.usdt-trc20.except_countries', '');
    expect(array_keys(app(PayoutMethodRegistry::class)->availableIn('NP')))->toBe(['esewa', 'khalti', 'usdt-trc20']);
});

it('reads a four-letter payout currency and the fee rules from config', function () {
    $method = PayoutMethod::fromConfig('usdt-trc20', config('payouts.methods.usdt-trc20'));

    expect($method->payoutCurrency)->toBe('USDT')
        ->and($method->payoutDecimals)->toBe(6)
        ->and($method->accountScope())->toBe('crypto-tron')
        ->and($method->feeFor(Money::fromDecimalString('5', Currency::USD))->toDecimalString())->toBe('0.500000')
        ->and($method->feeFor(Money::fromDecimalString('10', Currency::USD))->isZero())->toBeTrue();
});

// ---------------------------------------------------------------------
// Crypto payouts
// ---------------------------------------------------------------------

/**
 * @return array{0: User, 1: UserWalletAccounts}
 */
function cryptoWithdrawer(int $availableAtomic = 50_000_000, int $seed = 1): array
{
    $user = test()->withdrawalEligibleUser('US');
    $accounts = (new WalletAccountProvisioner)->provisionUserAccounts($user);
    test()->fundAccount($accounts->earningAvailable, $availableAtomic);

    return [$user, $accounts];
}

it('keeps eSewa for Nepal and crypto for other countries', function () {
    [$us] = cryptoWithdrawer();

    expectWithdrawalRefused(fn () => $this->withdrawals()->request($us, 'esewa', '9812345678', '5'), WithdrawalErrorCode::MethodNotInCountry);

    [$np] = $this->fundedWithdrawalUser();

    expectWithdrawalRefused(fn () => $this->withdrawals()->request($np, 'usdt-trc20', tronAddress(1), '5'), WithdrawalErrorCode::MethodNotInCountry);
});

it('checks the wallet address for the method network', function () {
    [$user] = cryptoWithdrawer();

    expectWithdrawalRefused(fn () => $this->withdrawals()->request($user, 'usdt-trc20', evmAddress(1), '5'), WithdrawalErrorCode::InvalidDestination);
    expectWithdrawalRefused(fn () => $this->withdrawals()->request($user, 'usdc-sol', tronAddress(1), '5'), WithdrawalErrorCode::InvalidDestination);

    // EVM addresses aren't case sensitive, so they are kept lowercased.
    $withdrawal = $this->withdrawals()->request($user, 'usdt-bep20', '  0x'.strtoupper(substr(evmAddress(1), 2)).'  ', '5');

    expect($withdrawal->destination)->toBe(evmAddress(1));
});

it('refuses to pay out to one of Ellipzo own deposit addresses', function () {
    configureCryptoDeposits();
    [$user] = cryptoWithdrawer();

    expectWithdrawalRefused(fn () => $this->withdrawals()->request($user, 'usdt-trc20', tronAddress(900), '5'), WithdrawalErrorCode::OwnDepositAddress);
});

it('applies the method minimum and the small-withdrawal fee', function () {
    [$user, $accounts] = cryptoWithdrawer();

    expectWithdrawalRefused(fn () => $this->withdrawals()->request($user, 'usdt-trc20', tronAddress(1), '4.99'), WithdrawalErrorCode::BelowMinimum);

    $small = $this->withdrawals()->request($user, 'usdt-trc20', tronAddress(1), '8');

    expect($small->fee_atomic)->toBe(500_000)
        ->and($small->payout_network)->toBe('trc20')
        ->and($small->amountToSend()->toDecimalString())->toBe('7.500000')
        ->and($this->balanceAtomic($accounts->earningHeld))->toBe(8_000_000);

    $this->withdrawals()->cancel($user, $small);

    $large = $this->withdrawals()->request($user, 'usdt-trc20', tronAddress(1), '10');

    expect($large->fee_atomic)->toBe(0);
});

it('pays a crypto withdrawal with a transaction hash and sends the fee to the platform', function () {
    [$user, $accounts] = cryptoWithdrawer();
    $staff = $this->payoutStaff();

    $withdrawal = $this->withdrawals()->request($user, 'usdt-trc20', tronAddress(1), '8');
    $this->withdrawals()->claim($staff, $withdrawal);

    expectWithdrawalRefused(fn () => $this->withdrawals()->markPaid($staff, $withdrawal, 'ESW-123', '7.5'), WithdrawalErrorCode::InvalidTransactionHash);
    expectWithdrawalRefused(fn () => $this->withdrawals()->markPaid($staff, $withdrawal, hexHash(1), '7.1234567'), WithdrawalErrorCode::InvalidPayoutAmount);

    $paid = $this->withdrawals()->markPaid($staff, $withdrawal, '0x'.strtoupper(hexHash(1)), '7.5');

    expect($paid->status)->toBe(WithdrawalStatus::Paid)
        ->and($paid->external_reference)->toBe(hexHash(1))
        ->and($paid->payout_currency)->toBe('USDT')
        ->and($paid->payout_decimals)->toBe(6)
        ->and($paid->payout_amount_minor)->toBe(7_500_000)
        ->and(WithdrawalService::formatPayoutMinor($paid->payout_amount_minor, 6))->toBe('7.50')
        ->and($this->balanceAtomic($accounts->earningHeld))->toBe(0)
        ->and($this->balanceAtomic($accounts->earningAvailable))->toBe(42_000_000);

    $provisioner = new WalletAccountProvisioner;
    $settlement = LedgerTransaction::query()->findOrFail($paid->settlement_transaction_id);
    $credits = $settlement->entries()->where('entry_type', LedgerEntryType::Credit->value)->get()->mapWithKeys(fn ($e) => [$e->wallet_account_id => (int) $e->amount_atomic]);

    expect($settlement->type)->toBe(LedgerTransactionType::WithdrawalSettlement)
        ->and($credits[$provisioner->providerClearingAccount('payout-usdt-trc20')->id])->toBe(7_500_000)
        ->and($credits[$provisioner->platformFeeAccount()->id])->toBe(500_000);

    // The paid notice shows the coin amount with its own decimals.
    expect(DB::table('notifications')->where('notifiable_id', $user->id)->pluck('data')->implode(' '))->toContain('USDT 7.50');
});

it('never records one transaction hash for two crypto withdrawals', function () {
    [$first] = cryptoWithdrawer(seed: 1);
    $second = $this->withdrawalEligibleUser('US');
    $this->fundAccount((new WalletAccountProvisioner)->provisionUserAccounts($second)->earningAvailable, 50_000_000);
    $staff = $this->payoutStaff();

    $a = $this->withdrawals()->request($first, 'usdt-trc20', tronAddress(1), '10');
    $b = $this->withdrawals()->request($second, 'usdt-trc20', tronAddress(2), '10');
    $this->withdrawals()->claim($staff, $a);
    $this->withdrawals()->claim($staff, $b);

    $this->withdrawals()->markPaid($staff, $a, hexHash(5), '10');

    expectWithdrawalRefused(fn () => $this->withdrawals()->markPaid($staff, $b, strtoupper(hexHash(5)), '10'), WithdrawalErrorCode::DuplicateReference);
});

it('holds withdrawals from two accounts to the same wallet, across coins on the same address format', function () {
    Config::set('payouts.methods.usdc-bep20', [
        ...config('payouts.methods.usdt-bep20'),
        'label' => 'USDC (BEP20)',
        'payout_currency' => 'USDC',
    ]);

    [$first] = cryptoWithdrawer();
    $second = $this->withdrawalEligibleUser('US');
    $this->fundAccount((new WalletAccountProvisioner)->provisionUserAccounts($second)->earningAvailable, 50_000_000);

    $address = evmAddress(7);

    $a = $this->withdrawals()->request($first, 'usdt-bep20', $address, '10');
    expect($a->isHeldForReview())->toBeFalse();

    // Typed in capitals and with another coin, it is still the same wallet.
    $b = $this->withdrawals()->request($second, 'usdc-bep20', '0x'.strtoupper(substr($address, 2)), '10');

    expect($b->isHeldForReview())->toBeTrue()
        ->and($b->review_reason)->toBe('This wallet address is also used by 1 other Ellipzo account.')
        ->and($a->fresh()->isHeldForReview())->toBeTrue();
});

it('keeps paying eSewa withdrawals in NPR with two decimals and no fee', function () {
    [$user] = $this->fundedWithdrawalUser();
    $staff = $this->payoutStaff();

    $withdrawal = $this->withdrawals()->request($user, 'esewa', '9812345678', '5');
    $this->withdrawals()->claim($staff, $withdrawal);
    $paid = $this->withdrawals()->markPaid($staff, $withdrawal, 'ESW-1', '667.5');

    expect($paid->fee_atomic)->toBe(0)
        ->and($paid->payout_amount_minor)->toBe(66_750)
        ->and($paid->payout_decimals)->toBe(2)
        ->and($paid->payout_network)->toBeNull();
});

// ---------------------------------------------------------------------
// Manual crypto deposits
// ---------------------------------------------------------------------

function cryptoDepositor(string $country = 'US'): User
{
    $user = test()->depositor($country);
    configureCryptoDeposits();

    return $user;
}

it('offers crypto deposits only once Ellipzo wallet address is set, and not in Nepal by default', function () {
    $registry = app(DepositMethodRegistry::class);
    test()->configureDeposits();

    expect(array_keys($registry->available('US')))->toBe([]);

    configureCryptoDeposits();

    expect(array_keys($registry->available('US')))->toBe(['usdt-trc20', 'usdt-bep20', 'usdc-sol'])
        ->and(array_keys($registry->available('NP')))->toBe(['esewa', 'khalti']);
});

it('takes a manual USDT deposit with its transaction hash and credits one USD per coin', function () {
    $user = cryptoDepositor();
    $staff = $this->depositStaff();

    $deposit = $this->deposits()->request($user, 'usdt-trc20', '25.5', '0x'.strtoupper(hexHash(1)));

    expect($deposit->currency)->toBe('USDT')
        ->and($deposit->network)->toBe('trc20')
        ->and($deposit->external_reference)->toBe(hexHash(1))
        ->and($deposit->status)->toBe(DepositStatus::Pending);

    $this->deposits()->claim($staff, $deposit);

    // A typed rate is ignored: a pegged coin is always one USD.
    $approved = $this->deposits()->approve($staff, $deposit, '25.49', '133.5');

    expect($approved->status)->toBe(DepositStatus::Approved)
        ->and($approved->exchange_rate)->toBe('1.0000')
        ->and($approved->exchange_rate_source)->toBe('pegged')
        ->and($approved->credited_amount_atomic)->toBe(25_490_000)
        ->and(cryptoAdvertisingBalance($user))->toBe(25_490_000);
});

it('uses the crypto limits in the coin, not the NPR ones', function () {
    $user = cryptoDepositor();

    expectDepositRefused(fn () => $this->deposits()->request($user, 'usdt-trc20', '9.99', hexHash(1)), DepositErrorCode::BelowMinimum);
    expectDepositRefused(fn () => $this->deposits()->request($user, 'usdt-trc20', '5000.01', hexHash(1)), DepositErrorCode::AboveMaximum);

    expect($this->deposits()->request($user, 'usdt-trc20', '10', hexHash(1))->amount_minor)->toBe(1_000);
});

it('refuses a hash that is not a transaction on the method network', function () {
    $user = cryptoDepositor();

    expectDepositRefused(fn () => $this->deposits()->request($user, 'usdt-trc20', '20', 'ABC12345'), DepositErrorCode::InvalidTransactionHash);
    expectDepositRefused(fn () => $this->deposits()->request($user, 'usdc-sol', '20', hexHash(1)), DepositErrorCode::InvalidTransactionHash);

    expect($this->deposits()->request($user, 'usdc-sol', '20', solanaSignature(1))->external_reference)->toBe(solanaSignature(1));
});

it('never takes one transaction hash for two deposits, however it is typed', function () {
    $user = cryptoDepositor();
    $other = $this->depositor('US');

    Config::set('deposits.methods.usdc-bep20', [
        ...config('deposits.methods.usdt-bep20'),
        'label' => 'USDC (BEP20)',
        'currency' => 'USDC',
    ]);

    $this->deposits()->request($user, 'usdt-bep20', '20', hexHash(3));

    expectDepositRefused(fn () => $this->deposits()->request($other, 'usdt-bep20', '20', '0x'.strtoupper(hexHash(3))), DepositErrorCode::DuplicateReference);
    expectDepositRefused(fn () => $this->deposits()->request($other, 'usdc-bep20', '20', hexHash(3)), DepositErrorCode::DuplicateReference);
});

it('keeps crypto deposits away from Nepal accounts by default', function () {
    $user = cryptoDepositor('NP');

    expectDepositRefused(fn () => $this->deposits()->request($user, 'usdt-trc20', '20', hexHash(1)), DepositErrorCode::MethodNotInCountry);
});

it('stores four-letter currencies in both currency columns', function () {
    $user = cryptoDepositor();

    $deposit = $this->deposits()->request($user, 'usdc-sol', '20', solanaSignature(9));

    expect(DB::table('deposit_requests')->where('id', $deposit->id)->value('currency'))->toBe('USDC');
});

// ---------------------------------------------------------------------
// NOWPayments (switched off by default)
// ---------------------------------------------------------------------

it('leaves NOWPayments off until it is switched on and its key is set', function () {
    $user = cryptoDepositor();
    $registry = app(DepositMethodRegistry::class);
    $method = $registry->find('usdt-trc20');

    expect($registry->acceptsOnline($method))->toBeFalse();

    Config::set('deposits.methods.usdt-trc20.online', true);
    expect($registry->acceptsOnline($registry->find('usdt-trc20')))->toBeFalse();

    Config::set('deposits.gateways.nowpayments.api_key', 'test-api-key');
    expect($registry->acceptsOnline($registry->find('usdt-trc20')))->toBeTrue();

    $this->app->detectEnvironment(fn () => 'production');
    expect($registry->acceptsOnline($registry->find('usdt-trc20')))->toBeFalse();

    expectDepositRefused(fn () => $this->deposits()->startOnline($user, 'usdt-trc20', '25'), DepositErrorCode::UnknownMethod);
});

it('opens a NOWPayments payment priced in USD and keeps the address and amount to send', function () {
    $user = cryptoDepositor();
    configureNowPayments();

    $deposit = startNowPayments($user, '25');

    expect($deposit->status)->toBe(DepositStatus::AwaitingPayment)
        ->and($deposit->gateway_token)->toBe('5524759814')
        ->and($deposit->gateway_pay_address)->toBe(tronAddress(555))
        ->and($deposit->gateway_pay_amount)->toBe('25.12')
        ->and($deposit->quoted_rate)->toBe('1.0000')
        ->and($deposit->network)->toBe('trc20');

    Http::assertSent(fn ($request) => $request->url() === NOWPAYMENTS_CREATE
        && $request->hasHeader('x-api-key', 'test-api-key')
        && $request['price_amount'] == 25
        && $request['price_currency'] === 'usd'
        && $request['pay_currency'] === 'usdttrc20'
        && $request['order_id'] === $deposit->id
        && $request['ipn_callback_url'] === route('payments.nowpayments.ipn'));
});

it('never shows an address that is not on the method network', function () {
    $user = cryptoDepositor();
    configureNowPayments();

    Http::fake(fn ($request) => Http::response([
        'payment_id' => '1',
        'payment_status' => 'waiting',
        'pay_address' => evmAddress(1),
        'pay_amount' => 25.12,
        'pay_currency' => 'usdttrc20',
        'order_id' => $request['order_id'],
    ], 201));

    expectDepositRefused(fn () => $this->deposits()->startOnline($user, 'usdt-trc20', '25'), DepositErrorCode::GatewayUnavailable);

    expect(DepositRequest::query()->sole()->status)->toBe(DepositStatus::Failed);
});

it('credits a finished NOWPayments payment exactly once, after asking NOWPayments', function () {
    $user = cryptoDepositor();
    configureNowPayments();
    $deposit = startNowPayments($user, '25');

    Http::fake([NOWPAYMENTS_STATUS => Http::sequence()
        ->push(nowPaymentsStatus($deposit, 'confirming'))
        ->push(nowPaymentsStatus($deposit))
        ->push(nowPaymentsStatus($deposit))]);

    expect($this->deposits()->checkOnline($deposit)->status)->toBe(DepositStatus::AwaitingPayment);

    $paid = $this->deposits()->checkOnline($deposit->fresh());
    $again = $this->deposits()->checkOnline($paid->fresh());

    expect($paid->status)->toBe(DepositStatus::Approved)
        ->and($paid->gateway_transaction_id)->toBe(hexHash(77))
        ->and($paid->exchange_rate_source)->toBe('pegged')
        ->and($paid->credited_amount_atomic)->toBe(25_000_000)
        ->and($again->status)->toBe(DepositStatus::Approved)
        ->and(cryptoAdvertisingBalance($user))->toBe(25_000_000)
        ->and(LedgerTransaction::query()->where('type', LedgerTransactionType::DepositCredit->value)->count())->toBe(1);

    Http::assertSent(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '/payment/5524759814'));
});

it('sends partial, refunded and mismatched NOWPayments payments to staff, and closes expired ones', function (string $status, array $overrides, DepositStatus $expected) {
    $user = cryptoDepositor();
    configureNowPayments();
    $deposit = startNowPayments($user, '25');

    Http::fake([NOWPAYMENTS_STATUS => Http::response(nowPaymentsStatus($deposit, $status, $overrides))]);

    expect($this->deposits()->checkOnline($deposit)->status)->toBe($expected)
        ->and(cryptoAdvertisingBalance($user))->toBe(0);
})->with([
    'partially paid' => ['partially_paid', [], DepositStatus::Pending],
    'refunded' => ['refunded', [], DepositStatus::Pending],
    'another USD price' => ['finished', ['price_amount' => 20], DepositStatus::Pending],
    'another coin' => ['finished', ['pay_currency' => 'usdtbsc'], DepositStatus::Pending],
    'expired' => ['expired', [], DepositStatus::Failed],
]);

it('ignores a NOWPayments answer about another order', function () {
    $user = cryptoDepositor();
    configureNowPayments();
    $deposit = startNowPayments($user, '25');

    Http::fake([NOWPAYMENTS_STATUS => Http::response(nowPaymentsStatus($deposit, 'finished', ['order_id' => 'someone-else']))]);

    expect($this->deposits()->checkOnline($deposit)->status)->toBe(DepositStatus::AwaitingPayment)
        ->and(cryptoAdvertisingBalance($user))->toBe(0);
});

it('will not credit a NOWPayments transfer already claimed as a manual deposit', function () {
    $user = cryptoDepositor();
    configureNowPayments();
    $deposit = startNowPayments($user, '25');

    $this->deposits()->request($this->depositor('US'), 'usdt-trc20', '25', hexHash(77));

    Http::fake([NOWPAYMENTS_STATUS => Http::response(nowPaymentsStatus($deposit))]);

    $checked = $this->deposits()->checkOnline($deposit);

    expect($checked->status)->toBe(DepositStatus::Pending)
        ->and($checked->review_reason)->toContain('already used for another deposit')
        ->and(cryptoAdvertisingBalance($user))->toBe(0);
});

it('checks a deposit early on a correctly signed NOWPayments callback, and only then', function () {
    $user = cryptoDepositor();
    configureNowPayments();
    $deposit = startNowPayments($user, '25');

    Http::fake([NOWPAYMENTS_STATUS => Http::response(nowPaymentsStatus($deposit))]);

    // The callback claims "finished", but only the status check counts.
    $payload = ['payment_id' => (int) $deposit->gateway_token, 'order_id' => $deposit->id, 'payment_status' => 'finished', 'price_amount' => 25];

    $this->postJson('/payments/nowpayments/ipn', $payload, ['x-nowpayments-sig' => str_repeat('a', 128)])->assertStatus(401);
    expect($deposit->fresh()->status)->toBe(DepositStatus::AwaitingPayment);

    $this->postJson('/payments/nowpayments/ipn', $payload, ['x-nowpayments-sig' => signNowPayments($payload, 'wrong-secret')])->assertStatus(401);

    $this->postJson('/payments/nowpayments/ipn', $payload, ['x-nowpayments-sig' => signNowPayments($payload)])->assertOk();

    expect($deposit->fresh()->status)->toBe(DepositStatus::Approved)
        ->and(cryptoAdvertisingBalance($user))->toBe(25_000_000);

    Http::assertSent(fn ($request) => $request->method() === 'GET' && str_ends_with($request->url(), '/payment/5524759814'));
});

it('does nothing for a signed callback that matches no deposit of ours', function () {
    $user = cryptoDepositor();
    configureNowPayments();
    $deposit = startNowPayments($user, '25');
    Http::fake([NOWPAYMENTS_STATUS => Http::response(nowPaymentsStatus($deposit))]);

    $payload = ['payment_id' => 999, 'order_id' => $deposit->id, 'payment_status' => 'finished'];

    $this->postJson('/payments/nowpayments/ipn', $payload, ['x-nowpayments-sig' => signNowPayments($payload)])->assertOk();

    expect($deposit->fresh()->status)->toBe(DepositStatus::AwaitingPayment);
    Http::assertNotSent(fn ($request) => $request->method() === 'GET');
});

it('turns the callback route off when no IPN secret is set', function () {
    configureNowPayments(ipnSecret: '');

    $this->postJson('/payments/nowpayments/ipn', ['payment_id' => 1])->assertNotFound();
});

it('sends the advertiser back to the Funds page, which shows where to send a NOWPayments payment', function () {
    $user = cryptoDepositor();
    configureNowPayments();

    Http::fake(fn ($request) => Http::response([
        'payment_id' => '4242424242',
        'payment_status' => 'waiting',
        'pay_address' => tronAddress(555),
        'pay_amount' => 25.12,
        'pay_currency' => 'usdttrc20',
        'order_id' => $request['order_id'],
    ], 201));

    $this->actingAs($user)
        ->post('/advertise/funds/online', ['method' => 'usdt-trc20', 'amount' => '25'])
        ->assertRedirect(route('advertise.funds.index'))
        ->assertSessionHas('status', 'deposit-send-crypto');

    $this->actingAs($user)
        ->get('/advertise/funds')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('deposits.0.payTo.address', tronAddress(555))
            ->where('deposits.0.payTo.amount', '25.12')
            ->where('deposits.0.payTo.currency', 'USDT')
            ->where('deposits.0.networkLabel', 'TRON (TRC20)')
            ->where('methods.0.key', 'usdt-trc20')
            ->where('methods.0.limits.minimum', '10.00'));
});

it('shows only the methods offered in the user country on the Withdrawals page', function () {
    [$user] = cryptoWithdrawer();
    $user->markEmailAsVerified();

    $this->actingAs($user)
        ->get('/withdrawals')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('methods', 3)
            ->where('methods.0.key', 'usdt-trc20')
            ->where('methods.0.networkLabel', 'TRON (TRC20)')
            ->where('methods.0.fee', '0.500000'));
});
