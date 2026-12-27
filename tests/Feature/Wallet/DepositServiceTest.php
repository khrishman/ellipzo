<?php

use App\Domain\Wallet\Enums\DepositErrorCode;
use App\Domain\Wallet\Enums\DepositStatus;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Enums\RelatedEntityType;
use App\Domain\Wallet\Exceptions\DepositException;
use App\Domain\Wallet\Exceptions\LedgerInvariantViolationException;
use App\Domain\Wallet\Models\DepositRequest;
use App\Domain\Wallet\Models\LedgerTransaction;
use App\Domain\Wallet\Services\DepositService;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function expectDepositError(Closure $action, DepositErrorCode $code): void
{
    try {
        $action();
    } catch (DepositException $exception) {
        expect($exception->reason)->toBe($code);

        return;
    }

    test()->fail("Expected the deposit to be refused with [{$code->value}].");
}

function advertisingAvailableAtomic(User $user): int
{
    $accounts = (new WalletAccountProvisioner)->provisionUserAccounts($user);

    return test()->balanceAtomic($accounts->advertisingAvailable);
}

beforeEach(function () {
    Storage::fake('local');
});

// ---------------------------------------------------------------------
// Requesting
// ---------------------------------------------------------------------

test('a request is recorded as pending and moves no money', function () {
    $user = $this->depositor();
    $ledgerBefore = LedgerTransaction::query()->count();

    $deposit = $this->deposits()->request($user, 'esewa', '5,000.50', ' 0abc12XY ');

    expect($deposit->status)->toBe(DepositStatus::Pending)
        ->and($deposit->amount_minor)->toBe(500_050)
        ->and($deposit->currency)->toBe('NPR')
        ->and($deposit->external_reference)->toBe('0abc12XY')
        ->and($deposit->reference_key)->toBe('0ABC12XY')
        ->and($deposit->proof_path)->toBeNull()
        ->and(LedgerTransaction::query()->count())->toBe($ledgerBefore)
        ->and(advertisingAvailableAtomic($user))->toBe(0);
});

test('bad input is refused before anything is written', function (string $method, string $amount, string $reference, DepositErrorCode $code) {
    $user = $this->depositor();

    expectDepositError(fn () => $this->deposits()->request($user, $method, $amount, $reference), $code);

    expect(DepositRequest::query()->count())->toBe(0);
})->with([
    'unknown method' => ['paypal', '1000', 'ABC12345', DepositErrorCode::UnknownMethod],
    'not a number' => ['esewa', '10 rupees', 'ABC12345', DepositErrorCode::InvalidAmount],
    'three decimals' => ['esewa', '1000.555', 'ABC12345', DepositErrorCode::InvalidAmount],
    'zero' => ['esewa', '0', 'ABC12345', DepositErrorCode::InvalidAmount],
    'below minimum' => ['esewa', '499.99', 'ABC12345', DepositErrorCode::BelowMinimum],
    'above maximum' => ['esewa', '100000.01', 'ABC12345', DepositErrorCode::AboveMaximum],
    'reference too short' => ['esewa', '1000', 'AB1', DepositErrorCode::InvalidReference],
    'reference with spaces' => ['esewa', '1000', 'ABC 12345', DepositErrorCode::InvalidReference],
]);

test('a manual method is not offered until its receiving account is set', function () {
    $user = $this->depositor();
    Config::set('deposits.methods.khalti.account', null);

    expectDepositError(fn () => $this->deposits()->request($user, 'khalti', '1000', 'ABC12345'), DepositErrorCode::UnknownMethod);
});

test('an automatic method is never offered without a working gateway flow', function () {
    $user = $this->depositor();
    Config::set('deposits.methods.esewa.mode', 'automatic');

    expectDepositError(fn () => $this->deposits()->request($user, 'esewa', '1000', 'ABC12345'), DepositErrorCode::UnknownMethod);
});

test('ineligible users and closed countries cannot deposit', function () {
    $this->configureDeposits();
    $this->enableCountryForDeposits();
    $noProfile = User::factory()->create();

    expectDepositError(fn () => $this->deposits()->request($noProfile, 'esewa', '1000', 'ABC12345'), DepositErrorCode::NotEligible);

    $depositsOff = $this->depositor('IN', depositsEnabled: false);
    expectDepositError(fn () => $this->deposits()->request($depositsOff, 'esewa', '1000', 'ABC12345'), DepositErrorCode::CountryNotEnabled);

    $advertisingOff = $this->depositor('BD', advertisingEnabled: false);
    expectDepositError(fn () => $this->deposits()->request($advertisingOff, 'esewa', '1000', 'ABC12345'), DepositErrorCode::CountryNotEnabled);
});

test('a transaction ID can be in only one live or approved request per method, whatever its case', function () {
    $first = $this->depositor();
    $second = $this->depositor();

    $this->deposits()->request($first, 'esewa', '1000', 'abc12345');

    expectDepositError(fn () => $this->deposits()->request($second, 'esewa', '1000', 'ABC12345'), DepositErrorCode::DuplicateReference);
    expectDepositError(fn () => $this->deposits()->request($first, 'esewa', '2000', 'abc12345'), DepositErrorCode::DuplicateReference);

    // The same ID on another provider is a different transaction.
    $this->deposits()->request($second, 'khalti', '1000', 'ABC12345');

    expect(DepositRequest::query()->count())->toBe(2);
});

test('an approved transaction ID can never be used again', function () {
    $user = $this->depositor();
    $staff = $this->depositStaff();
    $deposit = $this->deposits()->request($user, 'esewa', '1000', 'ABC12345');
    $this->deposits()->claim($staff, $deposit);
    $this->deposits()->approve($staff, $deposit);

    expectDepositError(fn () => $this->deposits()->request($user, 'esewa', '1000', 'abc12345'), DepositErrorCode::DuplicateReference);
});

test('a rejected or cancelled transaction ID can be sent again', function () {
    $user = $this->depositor();
    $staff = $this->depositStaff();
    $rejected = $this->deposits()->request($user, 'esewa', '1000', 'ABC12345');
    $this->deposits()->reject($staff, $rejected, 'The amount did not match the wallet.');

    $resent = $this->deposits()->request($user, 'esewa', '1100', 'ABC12345');
    $this->deposits()->cancel($user, $resent);

    $again = $this->deposits()->request($user, 'esewa', '1100', 'ABC12345');

    expect($again->status)->toBe(DepositStatus::Pending)
        ->and($this->deposits()->earlierRejectionsFor($again))->toBe(1);
});

test('the database itself refuses a second live request with the same transaction ID', function () {
    $user = $this->depositor();
    $this->deposits()->request($user, 'esewa', '1000', 'ABC12345');

    $insert = fn (string $status) => DB::table('deposit_requests')->insert([
        'id' => strtolower((string) Str::ulid()),
        'user_id' => $user->id,
        'deposit_method' => 'esewa',
        'deposit_mode' => 'manual',
        'amount_minor' => 100_000,
        'currency' => 'NPR',
        'external_reference' => 'abc12345',
        'reference_key' => 'ABC12345',
        'status' => $status,
        'correlation_id' => (string) Str::uuid(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $insert('rejected');

    expect(fn () => $insert('processing'))->toThrow(UniqueConstraintViolationException::class);
});

test('an advertiser can have only a limited number of deposits waiting', function () {
    $user = $this->depositor();

    $this->deposits()->request($user, 'esewa', '1000', 'ABC10001');
    $this->deposits()->request($user, 'esewa', '1000', 'ABC10002');
    $third = $this->deposits()->request($user, 'khalti', '1000', 'ABC10003');

    expectDepositError(fn () => $this->deposits()->request($user, 'esewa', '1000', 'ABC10004'), DepositErrorCode::TooManyOpen);

    $this->deposits()->cancel($user, $third);
    $this->deposits()->request($user, 'esewa', '1000', 'ABC10004');

    expect($this->deposits()->openCountFor($user))->toBe(3);
});

test('a screenshot is stored privately with the request', function () {
    $user = $this->depositor();

    $deposit = $this->deposits()->request($user, 'esewa', '1000', 'ABC12345', $this->pngProof());

    expect($deposit->proof_path)->toStartWith('deposit-proofs/'.$user->id.'/')
        ->and($deposit->proof_path)->toEndWith('.png');
    Storage::disk('local')->assertExists($deposit->proof_path);
});

test('a file that is not really an image is refused and not kept', function () {
    $user = $this->depositor();
    $fake = UploadedFile::fake()->createWithContent('proof.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

    expectDepositError(fn () => $this->deposits()->request($user, 'esewa', '1000', 'ABC12345', $fake), DepositErrorCode::InvalidProof);

    expect(Storage::disk('local')->allFiles())->toBe([])
        ->and(DepositRequest::query()->count())->toBe(0);
});

test('the screenshot is removed again when the request is refused', function () {
    $user = $this->depositor();
    $this->deposits()->request($user, 'esewa', '1000', 'ABC12345');

    expectDepositError(
        fn () => $this->deposits()->request($user, 'esewa', '1000', 'ABC12345', $this->pngProof()),
        DepositErrorCode::DuplicateReference,
    );

    expect(Storage::disk('local')->allFiles())->toBe([]);
});

test('an advertiser can cancel only their own pending deposit', function () {
    $user = $this->depositor();
    $other = $this->depositor();
    $staff = $this->depositStaff();
    $deposit = $this->deposits()->request($user, 'esewa', '1000', 'ABC12345');

    expectDepositError(fn () => $this->deposits()->cancel($other, $deposit), DepositErrorCode::NotPermitted);

    $this->deposits()->claim($staff, $deposit);
    expectDepositError(fn () => $this->deposits()->cancel($user, $deposit), DepositErrorCode::InvalidState);

    $second = $this->deposits()->request($user, 'esewa', '1000', 'ABC99999');
    $cancelled = $this->deposits()->cancel($user, $second);

    expect($cancelled->status)->toBe(DepositStatus::Cancelled)
        ->and($cancelled->cancelled_at)->not->toBeNull();
});

// ---------------------------------------------------------------------
// Staff
// ---------------------------------------------------------------------

test('only staff with deposits.approve can process deposits', function () {
    $user = $this->depositor();
    $deposit = $this->deposits()->request($user, 'esewa', '1000', 'ABC12345');

    expectDepositError(fn () => $this->deposits()->claim($this->depositStaff('moderator'), $deposit), DepositErrorCode::NotPermitted);
    expectDepositError(fn () => $this->deposits()->reject($user, $deposit, 'Not found in the wallet.'), DepositErrorCode::NotPermitted);
});

test('staff cannot process their own deposit', function () {
    $staff = $this->depositStaff();
    $this->configureDeposits();
    $this->enableCountryForDeposits();
    $staff->profile()->create(['date_of_birth' => now()->subYears(30)->toDateString(), 'country_code' => 'NP']);
    $deposit = $this->deposits()->request($staff->fresh(), 'esewa', '1000', 'ABC12345');

    expectDepositError(fn () => $this->deposits()->claim($staff, $deposit), DepositErrorCode::SelfProcessing);
});

test('a claim keeps other staff off a deposit until it expires', function () {
    $user = $this->depositor();
    $first = $this->depositStaff();
    $second = $this->depositStaff();
    $deposit = $this->deposits()->request($user, 'esewa', '1000', 'ABC12345');

    $this->deposits()->claim($first, $deposit);
    $this->deposits()->claim($first, $deposit);

    expectDepositError(fn () => $this->deposits()->claim($second, $deposit), DepositErrorCode::ClaimedByAnother);
    expectDepositError(fn () => $this->deposits()->reject($second, $deposit, 'Not found in the wallet.'), DepositErrorCode::ClaimedByAnother);

    $this->travel(31)->minutes();

    $taken = $this->deposits()->claim($second, $deposit);
    expect($taken->claimed_by)->toBe($second->id)
        ->and(AuditEvent::query()->where('action', 'deposit.claimed')->count())->toBe(2);
});

test('approving credits the advertising balance at the default rate', function () {
    $user = $this->depositor();
    $staff = $this->depositStaff();
    $deposit = $this->deposits()->request($user, 'esewa', '13350', 'ABC12345');

    $this->deposits()->claim($staff, $deposit);
    $approved = $this->deposits()->approve($staff, $deposit);

    expect($approved->status)->toBe(DepositStatus::Approved)
        ->and($approved->received_amount_minor)->toBe(1_335_000)
        ->and($approved->exchange_rate)->toBe('133.5000')
        ->and($approved->exchange_rate_source)->toBe('configured')
        ->and($approved->credited_amount_atomic)->toBe(100_000_000)
        ->and($approved->processed_by)->toBe($staff->id)
        ->and(advertisingAvailableAtomic($user))->toBe(100_000_000);

    $credit = LedgerTransaction::query()->findOrFail($approved->credit_transaction_id);
    expect($credit->type)->toBe(LedgerTransactionType::DepositCredit)
        ->and($credit->business_reference)->toBe('deposit_credit:'.$approved->id)
        ->and($credit->related_entity_type)->toBe(RelatedEntityType::DepositIntent)
        ->and($credit->related_entity_id)->toBe($approved->id);

    $clearing = (new WalletAccountProvisioner)->providerClearingAccount('deposit-esewa');
    expect($this->balanceAtomic($clearing))->toBe(100_000_000);

    $audit = AuditEvent::query()->where('action', 'deposit.approved')->sole();
    expect($audit->actor_id)->toBe($staff->id);
});

test('staff can record what really arrived and their own rate, rounded down to the cent', function () {
    $user = $this->depositor();
    $staff = $this->depositStaff();
    $deposit = $this->deposits()->request($user, 'khalti', '5000', 'ABC12345');

    $this->deposits()->claim($staff, $deposit);
    $approved = $this->deposits()->approve($staff, $deposit, '4990', '134.25');

    // 4990 / 134.25 = 37.1694... USD -> 37.16
    expect($approved->received_amount_minor)->toBe(499_000)
        ->and($approved->exchange_rate)->toBe('134.2500')
        ->and($approved->exchange_rate_source)->toBe('staff')
        ->and($approved->credited_amount_atomic)->toBe(37_160_000)
        ->and(advertisingAvailableAtomic($user))->toBe(37_160_000);
});

test('approving needs the deposit to be claimed by the same staff member', function () {
    $user = $this->depositor();
    $first = $this->depositStaff();
    $second = $this->depositStaff();
    $deposit = $this->deposits()->request($user, 'esewa', '1000', 'ABC12345');

    expectDepositError(fn () => $this->deposits()->approve($first, $deposit), DepositErrorCode::InvalidState);

    $this->deposits()->claim($first, $deposit);
    expectDepositError(fn () => $this->deposits()->approve($second, $deposit), DepositErrorCode::ClaimedByAnother);

    expect(advertisingAvailableAtomic($user))->toBe(0);
});

test('a deposit can be credited only once', function () {
    $user = $this->depositor();
    $staff = $this->depositStaff();
    $deposit = $this->deposits()->request($user, 'esewa', '1000', 'ABC12345');
    $this->deposits()->claim($staff, $deposit);
    $this->deposits()->approve($staff, $deposit);

    expectDepositError(fn () => $this->deposits()->approve($staff, $deposit), DepositErrorCode::InvalidState);
    expectDepositError(fn () => $this->deposits()->reject($staff, $deposit, 'Changed my mind.'), DepositErrorCode::InvalidState);

    expect(LedgerTransaction::query()->where('type', LedgerTransactionType::DepositCredit->value)->count())->toBe(1);
});

test('bad approval figures are refused and move no money', function (?string $received, ?string $rate, ?string $defaultRate, DepositErrorCode $code) {
    $user = $this->depositor();
    $staff = $this->depositStaff();
    Config::set('deposits.npr_per_usd', $defaultRate);
    $deposit = $this->deposits()->request($user, 'esewa', '1000', 'ABC12345');
    $this->deposits()->claim($staff, $deposit);

    expectDepositError(fn () => $this->deposits()->approve($staff, $deposit, $received, $rate), $code);

    expect($deposit->fresh()->status)->toBe(DepositStatus::Processing)
        ->and(advertisingAvailableAtomic($user))->toBe(0);
})->with([
    'no rate anywhere' => [null, null, null, DepositErrorCode::RateRequired],
    'rate not a number' => [null, 'abc', '133.50', DepositErrorCode::InvalidRate],
    'rate below 1' => [null, '0.5', '133.50', DepositErrorCode::InvalidRate],
    'rate with five decimals' => [null, '133.12345', '133.50', DepositErrorCode::InvalidRate],
    'broken default rate' => [null, null, 'lots', DepositErrorCode::InvalidRate],
    'received not a number' => ['many', null, '133.50', DepositErrorCode::InvalidReceivedAmount],
    'received is huge' => ['100000000.01', null, '133.50', DepositErrorCode::InvalidReceivedAmount],
    'worth under a cent' => ['0.01', null, '133.50', DepositErrorCode::CreditTooSmall],
]);

test('rejecting closes the deposit with a reason and moves no money', function () {
    $user = $this->depositor();
    $staff = $this->depositStaff();
    $deposit = $this->deposits()->request($user, 'esewa', '1000', 'ABC12345');
    $ledgerBefore = LedgerTransaction::query()->count();

    expectDepositError(fn () => $this->deposits()->reject($staff, $deposit, '   '), DepositErrorCode::InvalidReason);

    $rejected = $this->deposits()->reject($staff, $deposit, ' We could not find this transaction in our eSewa wallet. ');

    expect($rejected->status)->toBe(DepositStatus::Rejected)
        ->and($rejected->rejection_reason)->toBe('We could not find this transaction in our eSewa wallet.')
        ->and($rejected->processed_by)->toBe($staff->id)
        ->and(LedgerTransaction::query()->count())->toBe($ledgerBefore)
        ->and(AuditEvent::query()->where('action', 'deposit.rejected')->count())->toBe(1);
});

test('the credit is worked out in whole cents', function (int $minor, int $rateE4, int $expectedAtomic) {
    expect(DepositService::creditFor($minor, $rateE4)->atomic())->toBe($expectedAtomic);
})->with([
    'exact' => [1_335_000, 1_335_000, 100_000_000],
    'rounds down' => [100_000, 1_335_000, 7_490_000],
    'largest allowed amount' => [10_000_000_000, 10_000, 100_000_000_000_000],
]);

// ---------------------------------------------------------------------
// Model guards
// ---------------------------------------------------------------------

test('deposit rows cannot be written or deleted outside the service', function () {
    $user = $this->depositor();
    $deposit = $this->deposits()->request($user, 'esewa', '1000', 'ABC12345');

    $deposit->status = DepositStatus::Cancelled;
    $deposit->cancelled_at = now();
    expect(fn () => $deposit->save())->toThrow(LedgerInvariantViolationException::class);

    expect(fn () => DepositRequest::query()->whereKey($deposit->id)->firstOrFail()->delete())->toThrow(LogicException::class);

    $fresh = new DepositRequest;
    $fresh->user_id = $user->id;
    expect(fn () => $fresh->save())->toThrow(LedgerInvariantViolationException::class);
});
