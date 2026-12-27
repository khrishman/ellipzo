<?php

use App\Domain\Wallet\Enums\WithdrawalErrorCode;
use App\Domain\Wallet\Enums\WithdrawalStatus;
use App\Domain\Wallet\Exceptions\LedgerInvariantViolationException;
use App\Domain\Wallet\Exceptions\WithdrawalException;
use App\Domain\Wallet\Models\PayoutAccount;
use App\Domain\Wallet\Services\PayoutAccountFingerprint;
use App\Models\AuditEvent;

function expectSharedAccountError(Closure $action, WithdrawalErrorCode $code): void
{
    try {
        $action();
    } catch (WithdrawalException $exception) {
        expect($exception->reason)->toBe($code);

        return;
    }

    test()->fail("Expected the action to be refused with [{$code->value}].");
}

test('a payout account is stored only as a keyed hash', function () {
    [$user] = $this->fundedWithdrawalUser();

    $this->withdrawals()->request($user, 'esewa', '9812345678', '5');

    $account = PayoutAccount::query()->sole();
    expect($account->user_id)->toBe($user->id)
        ->and($account->method)->toBe('esewa')
        ->and($account->account_hash)->toBe(app(PayoutAccountFingerprint::class)->for('esewa', '9812345678'))
        ->and($account->account_hash)->not->toContain('9812345678')
        ->and($account->account_hash)->not->toBe(hash('sha256', 'esewa|9812345678'));
});

test('using the same account again does not add a second row', function () {
    [$user] = $this->fundedWithdrawalUser();
    $first = $this->withdrawals()->request($user, 'esewa', '9812345678', '5');
    $this->withdrawals()->cancel($user, $first);

    $second = $this->withdrawals()->request($user, 'esewa', '9812345678', '5');

    expect(PayoutAccount::query()->count())->toBe(1)
        ->and($second->isHeldForReview())->toBeFalse();
});

test('a second user withdrawing to the same number is held for review', function () {
    [$first] = $this->fundedWithdrawalUser();
    [$second] = $this->fundedWithdrawalUser();
    $firstWithdrawal = $this->withdrawals()->request($first, 'esewa', '9812345678', '5');
    $this->withdrawals()->cancel($first, $firstWithdrawal);

    $withdrawal = $this->withdrawals()->request($second, 'esewa', '9812345678', '5');

    expect($withdrawal->isHeldForReview())->toBeTrue()
        ->and($withdrawal->review_reason)->toBe('This eSewa account is also used by 1 other Ellipzo account.')
        ->and($withdrawal->review_flagged_at)->not->toBeNull()
        ->and($withdrawal->status)->toBe(WithdrawalStatus::Pending);
});

test('the same number on a different method is not treated as shared', function () {
    [$first] = $this->fundedWithdrawalUser();
    [$second] = $this->fundedWithdrawalUser();
    $this->withdrawals()->request($first, 'esewa', '9812345678', '5');

    $withdrawal = $this->withdrawals()->request($second, 'khalti', '9812345678', '5');

    expect($withdrawal->isHeldForReview())->toBeFalse();
});

test('the first user\'s open withdrawal to that number is held as well', function () {
    [$first] = $this->fundedWithdrawalUser();
    [$second] = $this->fundedWithdrawalUser();
    [$third] = $this->fundedWithdrawalUser();
    $firstWithdrawal = $this->withdrawals()->request($first, 'esewa', '9812345678', '5');

    $this->withdrawals()->request($second, 'esewa', '9812345678', '5');
    expect($firstWithdrawal->fresh()->isHeldForReview())->toBeTrue();

    $third = $this->withdrawals()->request($third, 'esewa', '9812345678', '5');
    expect($third->review_reason)->toBe('This eSewa account is also used by 2 other Ellipzo accounts.');
});

test('a held withdrawal cannot be paid until staff clear the hold', function () {
    $staff = $this->payoutStaff();
    [$first] = $this->fundedWithdrawalUser();
    [$second] = $this->fundedWithdrawalUser();
    $this->withdrawals()->cancel($first, $this->withdrawals()->request($first, 'esewa', '9812345678', '5'));
    $held = $this->withdrawals()->request($second, 'esewa', '9812345678', '5');
    $this->withdrawals()->claim($staff, $held);

    expectSharedAccountError(fn () => $this->withdrawals()->markPaid($staff, $held, 'ESW-1', '650'), WithdrawalErrorCode::HeldForReview);
    expect($held->fresh()->status)->toBe(WithdrawalStatus::Processing);

    $cleared = $this->withdrawals()->clearReview($staff, $held, 'Brothers sharing one eSewa wallet, checked by phone');
    expect($cleared->isHeldForReview())->toBeFalse()
        ->and($cleared->review_cleared_by)->toBe($staff->id)
        ->and(AuditEvent::query()->where('action', 'withdrawal.review_cleared')->sole()->reason)
        ->toBe('Brothers sharing one eSewa wallet, checked by phone');

    $paid = $this->withdrawals()->markPaid($staff, $held, 'ESW-1', '650');
    expect($paid->status)->toBe(WithdrawalStatus::Paid);
});

test('a held withdrawal can still be rejected, returning the money', function () {
    $staff = $this->payoutStaff();
    [$first] = $this->fundedWithdrawalUser();
    [$second, $accounts] = $this->fundedWithdrawalUser(5_000_000);
    $this->withdrawals()->request($first, 'esewa', '9812345678', '5');
    $held = $this->withdrawals()->request($second, 'esewa', '9812345678', '5');

    $this->withdrawals()->reject($staff, $held, 'This eSewa number belongs to another account.');

    expect($this->balanceAtomic($accounts->earningAvailable))->toBe(5_000_000);
});

test('clearing needs a hold, a note, permission, and someone other than the owner', function () {
    $staff = $this->payoutStaff();
    [$user] = $this->fundedWithdrawalUser();
    $notHeld = $this->withdrawals()->request($user, 'esewa', '9812345678', '5');

    expectSharedAccountError(fn () => $this->withdrawals()->clearReview($staff, $notHeld, 'Looks fine to me'), WithdrawalErrorCode::NotHeldForReview);
    expectSharedAccountError(fn () => $this->withdrawals()->clearReview($staff, $notHeld, '  '), WithdrawalErrorCode::InvalidReason);
    expectSharedAccountError(fn () => $this->withdrawals()->clearReview($this->payoutStaff('moderator'), $notHeld, 'Looks fine to me'), WithdrawalErrorCode::NotPermitted);
});

test('a later withdrawal to a shared number is held again after an earlier clear', function () {
    $staff = $this->payoutStaff();
    [$first] = $this->fundedWithdrawalUser();
    [$second] = $this->fundedWithdrawalUser();
    $this->withdrawals()->cancel($first, $this->withdrawals()->request($first, 'esewa', '9812345678', '5'));
    $held = $this->withdrawals()->request($second, 'esewa', '9812345678', '5');
    $this->withdrawals()->clearReview($staff, $held, 'Checked, same household');
    $this->withdrawals()->cancel($second, $held);

    $next = $this->withdrawals()->request($second, 'esewa', '9812345678', '5');

    expect($next->isHeldForReview())->toBeTrue();
});

test('payout accounts cannot be written outside WithdrawalService', function () {
    [$user] = $this->fundedWithdrawalUser();

    $account = new PayoutAccount;
    $account->user_id = $user->id;
    $account->method = 'esewa';
    $account->account_hash = str_repeat('a', 64);

    expect(fn () => $account->save())->toThrow(LedgerInvariantViolationException::class);
});
