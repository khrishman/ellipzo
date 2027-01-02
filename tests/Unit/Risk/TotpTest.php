<?php

use App\Support\TwoFactor\Base32;
use App\Support\TwoFactor\Totp;

// RFC 6238 appendix B, SHA-1 key "12345678901234567890", last 6 digits.
test('codes match the RFC 6238 test vectors', function (int $time, string $code) {
    $secret = Base32::encode('12345678901234567890');

    expect($secret)->toBe('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ')
        ->and(Totp::codeAt($secret, Totp::currentStep($time)))->toBe($code);
})->with([
    [59, '287082'],
    [1111111109, '081804'],
    [1111111111, '050471'],
    [1234567890, '005924'],
    [2000000000, '279037'],
]);

test('base32 round-trips random bytes', function () {
    $bytes = random_bytes(20);

    expect(Base32::decode(Base32::encode($bytes)))->toBe($bytes)
        ->and(Base32::decode('not base32!'))->toBeNull();
});

test('verify allows one step of clock drift and refuses reused steps', function () {
    $secret = Totp::generateSecret();
    $time = 1_700_000_000;
    $step = Totp::currentStep($time);

    expect(Totp::verify($secret, Totp::codeAt($secret, $step), null, $time))->toBe($step)
        ->and(Totp::verify($secret, Totp::codeAt($secret, $step - 1), null, $time))->toBe($step - 1)
        ->and(Totp::verify($secret, Totp::codeAt($secret, $step + 1), null, $time))->toBe($step + 1)
        ->and(Totp::verify($secret, Totp::codeAt($secret, $step - 2), null, $time))->toBeNull()
        ->and(Totp::verify($secret, Totp::codeAt($secret, $step), $step, $time))->toBeNull()
        ->and(Totp::verify($secret, 'abcdef', null, $time))->toBeNull();
});

test('the setup link carries the issuer, account and secret', function () {
    $url = Totp::otpauthUrl('Ellipzo', 'ram@example.com', 'ABCDEFGH');

    expect($url)->toStartWith('otpauth://totp/Ellipzo:ram%40example.com?')
        ->and($url)->toContain('secret=ABCDEFGH')
        ->and($url)->toContain('issuer=Ellipzo');
});
