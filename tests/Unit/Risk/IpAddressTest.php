<?php

use App\Domain\Risk\Support\IpAddress;

test('CIDR ranges match IPv4 and IPv6 addresses', function (string $ip, string $cidr, bool $expected) {
    expect(IpAddress::inCidr($ip, $cidr))->toBe($expected);
})->with([
    ['10.1.2.3', '10.0.0.0/8', true],
    ['11.1.2.3', '10.0.0.0/8', false],
    ['192.168.1.130', '192.168.1.128/25', true],
    ['192.168.1.127', '192.168.1.128/25', false],
    ['203.0.113.7', '203.0.113.7', true],
    ['2001:db8::1', '2001:db8::/32', true],
    ['2001:db9::1', '2001:db8::/32', false],
    ['10.1.2.3', '2001:db8::/32', false],
    ['10.1.2.3', 'garbage', false],
    ['10.1.2.3', '10.0.0.0/33', false],
]);

test('16-byte keys sort in address order and keep IPv4 apart from IPv6', function () {
    expect(strcmp(IpAddress::toBinary16('1.0.0.1'), IpAddress::toBinary16('1.0.0.2')))->toBeLessThan(0)
        ->and(strcmp(IpAddress::toBinary16('9.255.255.255'), IpAddress::toBinary16('10.0.0.0')))->toBeLessThan(0)
        ->and(strlen(IpAddress::toBinary16('::1')))->toBe(16)
        ->and(IpAddress::toBinary16('not an ip'))->toBeNull();
});
