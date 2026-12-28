<?php

use App\Domain\Wallet\Gateways\EsewaGateway;
use App\Domain\Wallet\Gateways\KhaltiGateway;

/*
|--------------------------------------------------------------------------
| Deposit methods and limits
|--------------------------------------------------------------------------
|
| How advertisers add money to their advertising balance. Each method can
| offer one or both ways to pay:
|
| Manual ("manual" => true): the advertiser sends money to Ellipzo's own
| wallet account (account below) and types the wallet's transaction ID.
| Finance staff check the merchant wallet, then approve or reject the
| request. Only offered once the account is set, because the advertiser
| needs to know where to send the money.
|
| Online ("online" => true): the advertiser pays on the gateway's own page
| (eSewa ePay, Khalti web checkout) and Ellipzo asks the gateway, server to
| server, whether the payment went through before it credits anything.
| Only offered when the gateway below is ready (keys set, and never a test
| environment on a production server) and npr_per_usd is set, because an
| online deposit is credited at the rate shown before paying. Off by
| default: turn it on per method once the merchant account is live.
|
| The key is also used for the provider clearing account
| (deposit-<key>), shared by both ways to pay because both land in the
| same merchant wallet, so keep it stable once a deposit has been made.
|
| reference_pattern is a PCRE checked against a manual transaction ID
| after trimming. Amounts are in the method's currency (NPR for eSewa and
| Khalti); the ledger stays USD, so every credit uses an exchange rate.
|
| All limits are placeholders until finalised.
|
*/

return [
    'methods' => [
        'esewa' => [
            'label' => 'eSewa',
            'enabled' => (bool) env('DEPOSIT_ESEWA_ENABLED', true),
            'manual' => (bool) env('DEPOSIT_ESEWA_MANUAL', true),
            'online' => (bool) env('DEPOSIT_ESEWA_ONLINE', false),
            'gateway' => EsewaGateway::class,
            'currency' => 'NPR',
            'account' => env('DEPOSIT_ESEWA_ACCOUNT'),
            'account_name' => env('DEPOSIT_ESEWA_ACCOUNT_NAME', 'Ellipzo'),
            'reference_label' => 'eSewa transaction ID',
            'reference_pattern' => '/^[A-Za-z0-9-]{6,40}$/',
        ],
        'khalti' => [
            'label' => 'Khalti',
            'enabled' => (bool) env('DEPOSIT_KHALTI_ENABLED', true),
            'manual' => (bool) env('DEPOSIT_KHALTI_MANUAL', true),
            'online' => (bool) env('DEPOSIT_KHALTI_ONLINE', false),
            'gateway' => KhaltiGateway::class,
            'currency' => 'NPR',
            'account' => env('DEPOSIT_KHALTI_ACCOUNT'),
            'account_name' => env('DEPOSIT_KHALTI_ACCOUNT_NAME', 'Ellipzo'),
            'reference_label' => 'Khalti transaction ID',
            'reference_pattern' => '/^[A-Za-z0-9-]{6,40}$/',
        ],
    ],

    // NPR per 1 USD used when staff approve a deposit without typing a
    // rate of their own, and quoted to an advertiser before an online
    // payment. Leave empty to make staff enter it every time (online
    // payments then stay off, because they need a rate up front).
    'npr_per_usd' => env('DEPOSIT_NPR_PER_USD'),

    'limits' => [
        // In the method's currency, as decimal strings.
        'minimum' => env('DEPOSIT_MINIMUM_NPR', '500'),
        'maximum_per_request' => env('DEPOSIT_MAXIMUM_NPR', '100000'),

        // Waiting (pending or being checked) requests one advertiser can
        // have at the same time.
        'max_open_per_user' => (int) env('DEPOSIT_MAX_OPEN_PER_USER', 3),
    ],

    // Optional screenshot of the payment. Stored on a private disk and
    // only shown to staff through an authorised route.
    'proof' => [
        'disk' => env('DEPOSIT_PROOF_DISK', 'local'),
        'max_kilobytes' => (int) env('DEPOSIT_PROOF_MAX_KB', 5120),
    ],

    // A claim older than this can be taken over by another staff member.
    'claim_timeout_minutes' => (int) env('DEPOSIT_CLAIM_TIMEOUT_MINUTES', 30),

    /*
    | Payment gateways for online deposits. "environment" is test or live.
    | Test uses the gateways' sandbox endpoints; a test gateway is never
    | offered when APP_ENV=production. The URLs are optional overrides of
    | the documented endpoints for each environment.
    |
    | eSewa's test merchant (EPAYTEST and its secret) is published in
    | eSewa's developer docs, so it is the default. Khalti has no public
    | test key: sign up at develop-admin.khalti.com for a sandbox key.
    */
    'gateways' => [
        'esewa' => [
            'environment' => env('ESEWA_ENVIRONMENT', 'test'),
            'product_code' => env('ESEWA_PRODUCT_CODE', 'EPAYTEST'),
            'secret_key' => env('ESEWA_SECRET_KEY', '8gBm/:&EnhH.1/q'),
            'form_url' => env('ESEWA_FORM_URL'),
            'status_url' => env('ESEWA_STATUS_URL'),
        ],
        'khalti' => [
            'environment' => env('KHALTI_ENVIRONMENT', 'test'),
            'secret_key' => env('KHALTI_SECRET_KEY'),
            'base_url' => env('KHALTI_BASE_URL'),
        ],
    ],

    'online' => [
        // How long the advertiser has to finish paying. Khalti's payment
        // links last 60 minutes; eSewa doesn't say, so the same is used.
        'expires_minutes' => (int) env('DEPOSIT_ONLINE_EXPIRES_MINUTES', 60),

        // deposits:check-online asks the gateway again about a payment
        // still waiting, at most this often.
        'recheck_minutes' => (int) env('DEPOSIT_ONLINE_RECHECK_MINUTES', 5),

        // A payment the gateway still can't settle after this long goes to
        // the staff deposit queue.
        'review_after_hours' => (int) env('DEPOSIT_ONLINE_REVIEW_AFTER_HOURS', 24),

        'timeout_seconds' => (int) env('DEPOSIT_GATEWAY_TIMEOUT_SECONDS', 15),
    ],
];
