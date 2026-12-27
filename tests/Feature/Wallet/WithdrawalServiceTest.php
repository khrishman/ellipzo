<?php

use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Enums\WithdrawalErrorCode;
use App\Domain\Wallet\Enums\WithdrawalStatus;
use App\Domain\Wallet\Exceptions\LedgerInvariantViolationException;
use App\Domain\Wallet\Exceptions\WithdrawalException;
use App\Domain\Wallet\Models\LedgerTransaction;
use App\Domain\Wallet\Models\WalletAccount;
use App\Domain\Wallet\Models\WithdrawalRequest;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function expectWithdrawalError(Closure $action, WithdrawalErrorCode $code): void
{
    try {
        $action();
    } catch (WithdrawalException $exception) {
        expect($exception->reason)->toBe($code);

        return;
    }

    test()->fail("Expected the withdrawal to be refused with [{$code->value}].");
}

// ---------------------------------------------------------------------
// Requesting
// ---------------------------------------------------------------------

test('a request locks the amount by moving it from available to held', function () {
    [$user, $accounts] = $this->fundedWithdrawalUser(50_000_000);

    $withdrawal = $this->withdrawals()->request($user, 'esewa', ' 9812345678 ', '20.50');

    expect($withdrawal->status)->toBe(WithdrawalStatus::Pending)
        ->and($withdrawal->amount_atomic)->toBe(20_500_000)
        ->and($withdrawal->destination)->toBe('9812345678')
        ->and($this->balanceAtomic($accounts->earningAvailable))->toBe(29_500_000)
        ->and($this->balanceAtomic($accounts->earningHeld))->toBe(20_500_000);

    $hold = LedgerTransaction::query()->findOrFail($withdrawal->hold_transaction_id);
    expect($hold->type)->toBe(LedgerTransactionType::WithdrawalHold)
        ->and($hold->business_reference)->toBe('withdrawal_hold:'.$withdrawal->id)
        ->and($hold->related_entity_id)->toBe($withdrawal->id);
});

test('a request larger than the available balance is refused and writes nothing', function () {
    [$user, $accounts] = $this->fundedWithdrawalUser(5_000_000);
    $ledgerCountBefore = LedgerTransaction::query()->count();

    expectWithdrawalError(fn () => $this->withdrawals()->request($user, 'esewa', '9812345678', '6'), WithdrawalErrorCode::InsufficientBalance);

    expect(WithdrawalRequest::query()->count())->toBe(0)
        ->and(LedgerTransaction::query()->count())->toBe($ledgerCountBefore)
        ->and($this->balanceAtomic($accounts->earningAvailable))->toBe(5_000_000);
});

test('a user can only have one open withdrawal at a time', function () {
    [$user] = $this->fundedWithdrawalUser(50_000_000);
    $this->withdrawals()->request($user, 'esewa', '9812345678', '5');

    expectWithdrawalError(fn () => $this->withdrawals()->request($user, 'esewa', '9812345678', '5'), WithdrawalErrorCode::OpenWithdrawalExists);

    expect(WithdrawalRequest::query()->where('user_id', $user->id)->count())->toBe(1);
});

test('the database itself refuses a second open withdrawal for the same user', function () {
    [$user] = $this->fundedWithdrawalUser(50_000_000);
    $this->withdrawals()->request($user, 'esewa', '9812345678', '5');

    $insert = fn (string $status) => DB::table('withdrawal_requests')->insert([
        'id' => strtolower((string) Str::ulid()),
        'user_id' => $user->id,
        'payout_method' => 'esewa',
        'payout_mode' => 'manual',
        'destination' => '9812345678',
        'amount_atomic' => 1_000_000,
        'currency_code' => 'USD',
        'status' => $status,
        'correlation_id' => (string) Str::uuid(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Finished requests never collide with each other or the open one.
    $insert('cancelled');
    $insert('rejected');

    expect(fn () => $insert('processing'))->toThrow(UniqueConstraintViolationException::class);
});

test('a new withdrawal can be requested once the open one is finished', function () {
    [$user] = $this->fundedWithdrawalUser(50_000_000);
    $first = $this->withdrawals()->request($user, 'esewa', '9812345678', '5');
    $this->withdrawals()->cancel($user, $first);

    $second = $this->withdrawals()->request($user, 'esewa', '9812345678', '5');

    expect($second->status)->toBe(WithdrawalStatus::Pending);
});

test('amounts outside the limits or with sub-cent precision are refused', function (string $amount, WithdrawalErrorCode $code) {
    [$user] = $this->fundedWithdrawalUser(500_000_000);

    expectWithdrawalError(fn () => $this->withdrawals()->request($user, 'esewa', '9812345678', $amount), $code);
})->with([
    'below minimum' => ['0.99', WithdrawalErrorCode::BelowMinimum],
    'above maximum' => ['100.01', WithdrawalErrorCode::AboveMaximum],
    'sub-cent' => ['5.001', WithdrawalErrorCode::InvalidAmount],
    'zero' => ['0', WithdrawalErrorCode::InvalidAmount],
    'negative' => ['-5', WithdrawalErrorCode::InvalidAmount],
    'not a number' => ['five', WithdrawalErrorCode::InvalidAmount],
]);

test('unknown, disabled or badly addressed payout methods are refused', function () {
    [$user] = $this->fundedWithdrawalUser(50_000_000);

    expectWithdrawalError(fn () => $this->withdrawals()->request($user, 'paypal', '9812345678', '5'), WithdrawalErrorCode::UnknownMethod);
    expectWithdrawalError(fn () => $this->withdrawals()->request($user, 'esewa', '12345', '5'), WithdrawalErrorCode::InvalidDestination);

    Config::set('payouts.methods.khalti.enabled', false);
    expectWithdrawalError(fn () => $this->withdrawals()->request($user, 'khalti', '9812345678', '5'), WithdrawalErrorCode::UnknownMethod);
});

test('payout methods come from config and can be marked automatic or manual', function () {
    Config::set('payouts.methods.usdt_trc20', [
        'label' => 'USDT (TRC20)',
        'mode' => 'automatic',
        'enabled' => true,
        'destination_label' => 'TRC20 wallet address',
        'destination_pattern' => '/^T[1-9A-HJ-NP-Za-km-z]{33}$/',
        'payout_currency' => 'USD',
    ]);
    [$user] = $this->fundedWithdrawalUser(50_000_000);

    $withdrawal = $this->withdrawals()->request($user, 'usdt_trc20', 'T'.str_repeat('A', 33), '5');

    expect($withdrawal->payout_mode->value)->toBe('automatic');
});

test('users who are not eligible, or whose country has withdrawals off, are refused', function () {
    $noProfile = User::factory()->create();
    expectWithdrawalError(fn () => $this->withdrawals()->request($noProfile, 'esewa', '9812345678', '5'), WithdrawalErrorCode::NotEligible);

    $user = $this->withdrawalEligibleUser('IN', withdrawalsEnabled: false);
    expectWithdrawalError(fn () => $this->withdrawals()->request($user, 'esewa', '9812345678', '5'), WithdrawalErrorCode::CountryNotEnabled);
});

test('paid and open withdrawals count toward the daily and 30-day limits, cancelled ones do not', function () {
    Config::set('payouts.limits.daily', '10.00');
    Config::set('payouts.limits.rolling_30_days', '15.00');
    [$user] = $this->fundedWithdrawalUser(100_000_000);
    $staff = $this->payoutStaff();

    $cancelled = $this->withdrawals()->request($user, 'esewa', '9812345678', '9');
    $this->withdrawals()->cancel($user, $cancelled);

    $paid = $this->withdrawals()->request($user, 'esewa', '9812345678', '6');
    $this->withdrawals()->claim($staff, $paid);
    $this->withdrawals()->markPaid($staff, $paid, 'ESW-1', '800');

    expectWithdrawalError(fn () => $this->withdrawals()->request($user, 'esewa', '9812345678', '5'), WithdrawalErrorCode::DailyLimitReached);

    $this->travel(2)->days();
    $this->withdrawals()->request($user, 'esewa', '9812345678', '9');
    // Second request was 9; now 6 + 9 = 15 within 30 days.
    $open = $this->withdrawals()->openRequestFor($user);
    $this->withdrawals()->cancel($user, $open);

    $this->travel(1)->days();
    expectWithdrawalError(fn () => $this->withdrawals()->request($user, 'esewa', '9812345678', '10'), WithdrawalErrorCode::MonthlyLimitReached);
});

// ---------------------------------------------------------------------
// Cancelling
// ---------------------------------------------------------------------

test('a user can cancel a pending withdrawal and gets the money back', function () {
    [$user, $accounts] = $this->fundedWithdrawalUser(20_000_000);
    $withdrawal = $this->withdrawals()->request($user, 'esewa', '9812345678', '20');

    $cancelled = $this->withdrawals()->cancel($user, $withdrawal);

    expect($cancelled->status)->toBe(WithdrawalStatus::Cancelled)
        ->and($this->balanceAtomic($accounts->earningAvailable))->toBe(20_000_000)
        ->and($this->balanceAtomic($accounts->earningHeld))->toBe(0)
        ->and(LedgerTransaction::query()->findOrFail($cancelled->release_transaction_id)->type)->toBe(LedgerTransactionType::WithdrawalRelease);

    expect($cancelled->fresh()->open_flag)->toBeNull();
});

test('a withdrawal that staff already claimed cannot be cancelled by the user', function () {
    [$user] = $this->fundedWithdrawalUser(20_000_000);
    $withdrawal = $this->withdrawals()->request($user, 'esewa', '9812345678', '5');
    $this->withdrawals()->claim($this->payoutStaff(), $withdrawal);

    expectWithdrawalError(fn () => $this->withdrawals()->cancel($user, $withdrawal), WithdrawalErrorCode::InvalidState);
});

test('nobody can cancel someone else\'s withdrawal', function () {
    [$user] = $this->fundedWithdrawalUser(20_000_000);
    $withdrawal = $this->withdrawals()->request($user, 'esewa', '9812345678', '5');

    expectWithdrawalError(fn () => $this->withdrawals()->cancel($this->withdrawalEligibleUser(), $withdrawal), WithdrawalErrorCode::NotPermitted);
});

// ---------------------------------------------------------------------
// Staff: claiming
// ---------------------------------------------------------------------

test('claiming moves a request to processing and records who has it', function () {
    [$user] = $this->fundedWithdrawalUser();
    $staff = $this->payoutStaff();
    $withdrawal = $this->withdrawals()->request($user, 'esewa', '9812345678', '5');

    $claimed = $this->withdrawals()->claim($staff, $withdrawal);

    expect($claimed->status)->toBe(WithdrawalStatus::Processing)
        ->and($claimed->claimed_by)->toBe($staff->id)
        ->and(AuditEvent::query()->where('action', 'withdrawal.claimed')->count())->toBe(1);

    // Claiming your own claim again changes nothing.
    $this->withdrawals()->claim($staff, $withdrawal);
    expect(AuditEvent::query()->where('action', 'withdrawal.claimed')->count())->toBe(1);
});

test('a live claim blocks other staff, but an expired one can be taken over', function () {
    Config::set('payouts.claim_timeout_minutes', 30);
    [$user] = $this->fundedWithdrawalUser();
    $first = $this->payoutStaff();
    $second = $this->payoutStaff();
    $withdrawal = $this->withdrawals()->request($user, 'esewa', '9812345678', '5');
    $this->withdrawals()->claim($first, $withdrawal);

    expectWithdrawalError(fn () => $this->withdrawals()->claim($second, $withdrawal), WithdrawalErrorCode::ClaimedByAnother);
    expectWithdrawalError(fn () => $this->withdrawals()->reject($second, $withdrawal, 'Wrong number'), WithdrawalErrorCode::ClaimedByAnother);

    $this->travel(31)->minutes();
    $taken = $this->withdrawals()->claim($second, $withdrawal);

    expect($taken->claimed_by)->toBe($second->id)
        ->and(AuditEvent::query()->where('action', 'withdrawal.claimed')->count())->toBe(2);

    expectWithdrawalError(fn () => $this->withdrawals()->markPaid($first, $withdrawal, 'ESW-1', '650'), WithdrawalErrorCode::ClaimedByAnother);
});

test('staff cannot process their own withdrawal', function () {
    $staff = $this->payoutStaff();
    $staff->profile()->create(['date_of_birth' => now()->subYears(30)->toDateString(), 'country_code' => 'NP']);
    $this->enableCountryForWithdrawals();
    $accounts = (new WalletAccountProvisioner)->provisionUserAccounts($staff);
    $this->fundAccount($accounts->earningAvailable, 10_000_000);
    $withdrawal = $this->withdrawals()->request($staff->fresh(), 'esewa', '9812345678', '5');

    expectWithdrawalError(fn () => $this->withdrawals()->claim($staff, $withdrawal), WithdrawalErrorCode::SelfProcessing);
    expectWithdrawalError(fn () => $this->withdrawals()->reject($staff, $withdrawal, 'Not allowed'), WithdrawalErrorCode::SelfProcessing);
});

test('staff without withdrawals.approve cannot process withdrawals', function () {
    [$user] = $this->fundedWithdrawalUser();
    $withdrawal = $this->withdrawals()->request($user, 'esewa', '9812345678', '5');

    expectWithdrawalError(fn () => $this->withdrawals()->claim($this->payoutStaff('moderator'), $withdrawal), WithdrawalErrorCode::NotPermitted);
    expectWithdrawalError(fn () => $this->withdrawals()->claim($this->withdrawalEligibleUser(), $withdrawal), WithdrawalErrorCode::NotPermitted);
});

// ---------------------------------------------------------------------
// Staff: marking paid
// ---------------------------------------------------------------------

test('marking a manual payout paid settles the held money to the method\'s clearing account', function () {
    [$user, $accounts] = $this->fundedWithdrawalUser(30_000_000);
    $staff = $this->payoutStaff();
    $withdrawal = $this->withdrawals()->request($user, 'khalti', '9812345678', '25');
    $this->withdrawals()->claim($staff, $withdrawal);

    $paid = $this->withdrawals()->markPaid($staff, $withdrawal, ' KHT-98765 ', '3337.50');

    expect($paid->status)->toBe(WithdrawalStatus::Paid)
        ->and($paid->external_reference)->toBe('KHT-98765')
        ->and($paid->payout_amount_minor)->toBe(333_750)
        ->and($paid->payout_currency)->toBe('NPR')
        ->and($paid->processed_by)->toBe($staff->id)
        ->and($this->balanceAtomic($accounts->earningAvailable))->toBe(5_000_000)
        ->and($this->balanceAtomic($accounts->earningHeld))->toBe(0)
        ->and($this->withdrawals()->paidTotalFor($user)->atomic())->toBe(25_000_000);

    $clearing = WalletAccount::query()->where('scope_key', 'payout-khalti')->firstOrFail();
    expect($this->balanceAtomic($clearing))->toBe(-25_000_000);

    $settlement = LedgerTransaction::query()->findOrFail($paid->settlement_transaction_id);
    expect($settlement->type)->toBe(LedgerTransactionType::WithdrawalSettlement)
        ->and($settlement->actor_id)->toBe($staff->id);

    $audit = AuditEvent::query()->where('action', 'withdrawal.paid')->firstOrFail();
    expect($audit->entity_key)->toBe($paid->id)
        ->and($audit->after_state['external_reference'])->toBe('KHT-98765');
});

test('a withdrawal must be claimed by you before you can mark it paid', function () {
    [$user] = $this->fundedWithdrawalUser();
    $staff = $this->payoutStaff();
    $withdrawal = $this->withdrawals()->request($user, 'esewa', '9812345678', '5');

    expectWithdrawalError(fn () => $this->withdrawals()->markPaid($staff, $withdrawal, 'ESW-1', '650'), WithdrawalErrorCode::InvalidState);
});

test('manual payouts need the amount actually sent and a reference', function () {
    [$user] = $this->fundedWithdrawalUser();
    $staff = $this->payoutStaff();
    $withdrawal = $this->withdrawals()->request($user, 'esewa', '9812345678', '5');
    $this->withdrawals()->claim($staff, $withdrawal);

    expectWithdrawalError(fn () => $this->withdrawals()->markPaid($staff, $withdrawal, 'ESW-1', null), WithdrawalErrorCode::InvalidPayoutAmount);
    expectWithdrawalError(fn () => $this->withdrawals()->markPaid($staff, $withdrawal, 'ESW-1', '12.345'), WithdrawalErrorCode::InvalidPayoutAmount);
    expectWithdrawalError(fn () => $this->withdrawals()->markPaid($staff, $withdrawal, '   ', '650'), WithdrawalErrorCode::InvalidReference);

    expect($withdrawal->fresh()->status)->toBe(WithdrawalStatus::Processing);
});

test('one provider reference can only close one withdrawal per method', function () {
    $staff = $this->payoutStaff();
    [$firstUser] = $this->fundedWithdrawalUser();
    [$secondUser] = $this->fundedWithdrawalUser();
    $first = $this->withdrawals()->request($firstUser, 'esewa', '9812345678', '5');
    $second = $this->withdrawals()->request($secondUser, 'esewa', '9812345679', '5');
    $this->withdrawals()->claim($staff, $first);
    $this->withdrawals()->claim($staff, $second);
    $this->withdrawals()->markPaid($staff, $first, 'ESW-SAME', '650');

    expectWithdrawalError(fn () => $this->withdrawals()->markPaid($staff, $second, 'ESW-SAME', '650'), WithdrawalErrorCode::DuplicateReference);

    expect($second->fresh()->status)->toBe(WithdrawalStatus::Processing);
});

// ---------------------------------------------------------------------
// Staff: rejecting
// ---------------------------------------------------------------------

test('rejecting returns the money to available and keeps the reason', function (bool $claimFirst) {
    [$user, $accounts] = $this->fundedWithdrawalUser(10_000_000);
    $staff = $this->payoutStaff();
    $withdrawal = $this->withdrawals()->request($user, 'esewa', '9812345678', '10');

    if ($claimFirst) {
        $this->withdrawals()->claim($staff, $withdrawal);
    }

    $rejected = $this->withdrawals()->reject($staff, $withdrawal, 'The eSewa ID is not registered.');

    expect($rejected->status)->toBe(WithdrawalStatus::Rejected)
        ->and($rejected->rejection_reason)->toBe('The eSewa ID is not registered.')
        ->and($this->balanceAtomic($accounts->earningAvailable))->toBe(10_000_000)
        ->and($this->balanceAtomic($accounts->earningHeld))->toBe(0)
        ->and(AuditEvent::query()->where('action', 'withdrawal.rejected')->count())->toBe(1);
})->with(['from pending' => false, 'from processing' => true]);

test('a paid withdrawal cannot be rejected', function () {
    [$user] = $this->fundedWithdrawalUser();
    $staff = $this->payoutStaff();
    $withdrawal = $this->withdrawals()->request($user, 'esewa', '9812345678', '5');
    $this->withdrawals()->claim($staff, $withdrawal);
    $this->withdrawals()->markPaid($staff, $withdrawal, 'ESW-1', '650');

    expectWithdrawalError(fn () => $this->withdrawals()->reject($staff, $withdrawal, 'Too late now'), WithdrawalErrorCode::InvalidState);
});

// ---------------------------------------------------------------------
// Model guards
// ---------------------------------------------------------------------

test('withdrawal requests cannot be written outside WithdrawalService', function () {
    [$user] = $this->fundedWithdrawalUser();
    $withdrawal = $this->withdrawals()->request($user, 'esewa', '9812345678', '5');

    $withdrawal->status = WithdrawalStatus::Paid;
    expect(fn () => $withdrawal->save())->toThrow(LedgerInvariantViolationException::class);

    $fresh = new WithdrawalRequest;
    $fresh->user_id = $user->id;
    expect(fn () => $fresh->save())->toThrow(LedgerInvariantViolationException::class);

    expect(fn () => $withdrawal->delete())->toThrow(LogicException::class);
});
