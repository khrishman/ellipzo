<?php

declare(strict_types=1);

namespace App\Domain\Risk\Detectors;

use App\Domain\Risk\Contracts\ProxyDetector;
use App\Domain\Risk\Support\IpAddress;
use Illuminate\Http\Request;

/**
 * Matches the IP against a local file of CIDR ranges (data centres, VPN
 * exits), and optionally looks for proxy headers. Needs no outside
 * account. A missing file simply matches nothing.
 */
final class LocalProxyCheck implements ProxyDetector
{
    private const array PROXY_HEADERS = ['Via', 'X-Proxy-ID', 'Proxy-Connection', 'X-BlueCoat-Via'];

    /** @var array<string, list<string>> ranges per file path, read once per process */
    private static array $cache = [];

    public function __construct(
        private readonly ?string $rangesPath,
        private readonly bool $headerHeuristics = false,
    ) {}

    public function check(Request $request, string $ip): ?string
    {
        foreach ($this->ranges() as $range) {
            if (IpAddress::inCidr($ip, $range)) {
                return "IP is in a listed VPN or data-centre range ({$range})";
            }
        }

        if ($this->headerHeuristics) {
            foreach (self::PROXY_HEADERS as $header) {
                if ($request->headers->has($header)) {
                    return "Request carried a proxy header ({$header})";
                }
            }
        }

        return null;
    }

    /** @return list<string> */
    private function ranges(): array
    {
        $path = $this->rangesPath;

        if ($path === null || $path === '') {
            return [];
        }

        if (! array_key_exists($path, self::$cache)) {
            $ranges = [];

            if (is_file($path) && is_readable($path)) {
                foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                    $line = trim(explode('#', $line, 2)[0]);

                    if ($line !== '') {
                        $ranges[] = $line;
                    }
                }
            }

            self::$cache[$path] = $ranges;
        }

        return self::$cache[$path];
    }

    public static function forgetCache(): void
    {
        self::$cache = [];
    }
}
