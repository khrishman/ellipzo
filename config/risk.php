<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Fraud checks
|--------------------------------------------------------------------------
|
| Ellipzo records the IP address, browser and a device id on sign-up,
| login, task submission and withdrawal requests, and raises flags for
| staff to review on /admin/risk. Nothing here bans anyone: a flag only
| asks staff to look, and only the kinds listed in hold_withdrawals_for
| pause withdrawals until staff clear them.
|
| None of this needs an outside account. The proxy and country checks
| are off until you switch them on, and each has a hook for a paid
| provider later.
|
*/

return [

    'enabled' => (bool) env('RISK_SIGNALS_ENABLED', true),

    // Signals (IP, browser, device id) older than this are deleted by
    // the daily risk:prune-signals command. Flags are kept.
    'retention_days' => (int) env('RISK_SIGNAL_RETENTION_DAYS', 180),

    'cookies' => [
        // Random id set by the server (encrypted, http-only). Two
        // accounts carrying the same one used the same browser.
        'device' => 'ellipzo_device',
        'device_lifetime_days' => 730,
        // A short hash of the browser's screen size, time zone, language
        // and similar traits, set by the site's own script. Weak on its
        // own (many phones look alike), so it only counts together with
        // a matching IP address.
        'fingerprint' => 'ellipzo_fp',
    ],

    'duplicates' => [
        // Another account seen with the same device id within this many
        // days raises a "shared device" flag.
        'device_window_days' => (int) env('RISK_DEVICE_WINDOW_DAYS', 90),

        // Same IP address within this many days...
        'ip_window_days' => (int) env('RISK_IP_WINDOW_DAYS', 30),

        // ...counts only when at least this many accounts (this one
        // included) share it. Mobile networks in Nepal put many people
        // behind one address, so keep this above 2.
        'ip_min_accounts' => (int) env('RISK_IP_MIN_ACCOUNTS', 3),

        // At most this many linked account ids are kept on one flag.
        'max_linked_accounts' => 50,
    ],

    // Flag kinds that pause the account's withdrawals until staff clear
    // them. Comma-separated: shared_device, shared_ip,
    // shared_payout_account, proxy, country_mismatch. A shared payout
    // number already holds the withdrawal by itself (see
    // WithdrawalService), so it is not listed by default.
    'hold_withdrawals_for' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('RISK_HOLD_WITHDRAWALS_FOR', 'shared_device')),
    ))),

    'proxy' => [
        // off   - no check (default).
        // local - match the IP against ranges_path (one CIDR per line,
        //         # for comments), for example a public list of data
        //         centre and VPN ranges you download yourself.
        // A class name implementing App\Domain\Risk\Contracts\ProxyDetector
        // plugs in a paid provider later.
        'driver' => env('RISK_PROXY_DRIVER', 'off'),
        'ranges_path' => env('RISK_PROXY_RANGES_PATH', storage_path('app/risk/proxy-ranges.txt')),
        // Also treat proxy headers (Via, X-Proxy-ID, Proxy-Connection) as
        // a sign. Leave off behind Cloudflare or another CDN, which can
        // add them for everyone.
        'header_heuristics' => (bool) env('RISK_PROXY_HEADER_HEURISTICS', false),
    ],

    'geoip' => [
        // off      - no IP country (default).
        // header   - read the country from a header your CDN adds, for
        //            example Cloudflare's CF-IPCountry (free, no extra
        //            account beyond Cloudflare itself).
        // database - look the IP up in ranges imported with
        //            php artisan risk:import-ip-countries <file.csv[.gz]>
        //            (start,end,country per line, the format of DB-IP's
        //            free "IP to Country Lite" file).
        // A class name implementing App\Domain\Risk\Contracts\IpCountryResolver
        // plugs in a provider later.
        'driver' => env('RISK_GEOIP_DRIVER', 'off'),
        'header' => env('RISK_GEOIP_HEADER', 'CF-IPCountry'),
    ],

];
