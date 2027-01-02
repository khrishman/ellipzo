<?php

/*
|--------------------------------------------------------------------------
| Payout methods and withdrawal limits
|--------------------------------------------------------------------------
|
| Every method is either "automatic" (paid by a provider integration) or
| "manual" (a finance operator sends the money by hand and records the
| provider's transaction reference). eSewa and Khalti are manual,
| secondary methods. Primary methods are still to be decided - add them
| here as new keys; the key is also used as the provider clearing account
| identifier, so it must stay stable once a payout has been made with it.
|
| destination_pattern is a PCRE checked against the trimmed destination
| the user types. payout_currency is the currency the money is actually
| sent in; the ledger itself stays USD (see App\Domain\Shared\Money\Currency).
|
| All limits are USD decimal strings and are placeholders until finalised.
|
| countries / except_countries limit where a method is offered (a list or
| a comma-separated string of ISO country codes; empty "countries" means
| every country). The user's country must also have withdrawals switched
| on in country settings.
|
| Crypto methods (network set) are paid by hand from Ellipzo's own
| wallet: finance sends the coin on the named network and records the
| transaction hash. The address the user types is checked for that
| network. Optional per method:
|   minimum_usd        - raises the global minimum for this method
|   fee_usd            - flat fee kept from the withdrawal (default 0)
|   fee_free_from_usd  - no fee from this amount upwards
|   payout_decimals    - decimals finance can record for the amount sent
|   provider           - a payout provider from "providers" below that can
|                        send this method's payouts (staff still choose
|                        which requests to send and confirm each batch)
|   provider_currency  - the provider's code for this coin and network
|
| Automatic payouts: with a provider set and switched on, staff pick
| waiting crypto requests in the payout queue and press "Send with
| NOWPayments". The requests go out as one batch from Ellipzo's NOWPayments
| balance once a staff member types the batch's 2FA code. Each request is
| marked paid only when NOWPayments reports it finished with a transaction
| hash. Held requests are never sent, and staff can always fall back to
| paying by hand. Off by default.
|
*/

$cryptoCountries = env('PAYOUT_CRYPTO_COUNTRIES', '');
$cryptoExceptCountries = env('PAYOUT_CRYPTO_EXCEPT_COUNTRIES', 'NP');

return [
    'methods' => [
        'esewa' => [
            'label' => 'eSewa',
            'mode' => 'manual',
            'enabled' => (bool) env('PAYOUT_ESEWA_ENABLED', true),
            'destination_label' => 'eSewa ID (mobile number)',
            'destination_pattern' => '/^9[678]\d{8}$/',
            'payout_currency' => 'NPR',
            'countries' => env('PAYOUT_ESEWA_COUNTRIES', 'NP'),
        ],
        'khalti' => [
            'label' => 'Khalti',
            'mode' => 'manual',
            'enabled' => (bool) env('PAYOUT_KHALTI_ENABLED', true),
            'destination_label' => 'Khalti ID (mobile number)',
            'destination_pattern' => '/^9[678]\d{8}$/',
            'payout_currency' => 'NPR',
            'countries' => env('PAYOUT_KHALTI_COUNTRIES', 'NP'),
        ],

        'usdt-trc20' => [
            'label' => 'USDT (TRC20)',
            'mode' => 'manual',
            'enabled' => (bool) env('PAYOUT_USDT_TRC20_ENABLED', true),
            'network' => 'trc20',
            'destination_label' => 'USDT wallet address on TRON (TRC20)',
            'payout_currency' => 'USDT',
            'payout_decimals' => 6,
            'countries' => $cryptoCountries,
            'except_countries' => $cryptoExceptCountries,
            'minimum_usd' => env('PAYOUT_CRYPTO_MINIMUM_USD', '5.00'),
            'fee_usd' => env('PAYOUT_USDT_TRC20_FEE_USD', '0.50'),
            'fee_free_from_usd' => env('PAYOUT_CRYPTO_FEE_FREE_FROM_USD', '10.00'),
            'provider' => env('PAYOUT_USDT_TRC20_PROVIDER', env('PAYOUT_CRYPTO_PROVIDER')),
            'provider_currency' => env('PAYOUT_USDT_TRC20_NOWPAYMENTS_CODE', 'usdttrc20'),
        ],
        'usdt-bep20' => [
            'label' => 'USDT (BEP20)',
            'mode' => 'manual',
            'enabled' => (bool) env('PAYOUT_USDT_BEP20_ENABLED', true),
            'network' => 'bep20',
            'destination_label' => 'USDT wallet address on BNB Smart Chain (BEP20)',
            'payout_currency' => 'USDT',
            'payout_decimals' => 6,
            'countries' => $cryptoCountries,
            'except_countries' => $cryptoExceptCountries,
            'minimum_usd' => env('PAYOUT_CRYPTO_MINIMUM_USD', '5.00'),
            'fee_usd' => env('PAYOUT_USDT_BEP20_FEE_USD', '0.50'),
            'fee_free_from_usd' => env('PAYOUT_CRYPTO_FEE_FREE_FROM_USD', '10.00'),
            'provider' => env('PAYOUT_USDT_BEP20_PROVIDER', env('PAYOUT_CRYPTO_PROVIDER')),
            'provider_currency' => env('PAYOUT_USDT_BEP20_NOWPAYMENTS_CODE', 'usdtbsc'),
        ],
        'usdc-sol' => [
            'label' => 'USDC (Solana)',
            'mode' => 'manual',
            'enabled' => (bool) env('PAYOUT_USDC_SOL_ENABLED', true),
            'network' => 'solana',
            'destination_label' => 'USDC wallet address on Solana',
            'payout_currency' => 'USDC',
            'payout_decimals' => 6,
            'countries' => $cryptoCountries,
            'except_countries' => $cryptoExceptCountries,
            'minimum_usd' => env('PAYOUT_CRYPTO_MINIMUM_USD', '5.00'),
            'fee_usd' => env('PAYOUT_USDC_SOL_FEE_USD', '0.50'),
            'fee_free_from_usd' => env('PAYOUT_CRYPTO_FEE_FREE_FROM_USD', '10.00'),
            'provider' => env('PAYOUT_USDC_SOL_PROVIDER', env('PAYOUT_CRYPTO_PROVIDER')),
            'provider_currency' => env('PAYOUT_USDC_SOL_NOWPAYMENTS_CODE', 'usdcsol'),
        ],
    ],

    'limits' => [
        'minimum' => env('PAYOUT_MINIMUM_USD', '1.00'),
        'maximum_per_request' => env('PAYOUT_MAXIMUM_USD', '100.00'),
        'daily' => env('PAYOUT_DAILY_LIMIT_USD', '100.00'),
        'rolling_30_days' => env('PAYOUT_30_DAY_LIMIT_USD', '500.00'),
    ],

    /*
    | Payout providers. NOWPayments' payout API logs in with the dashboard
    | email and password (a token lasting 5 minutes) plus the API key, and
    | only accepts calls from IP addresses whitelisted in its dashboard.
    | Every batch must then be confirmed with a 2FA code (the NOWPayments
    | 2FA app, or an email), which a staff member types in the payout queue;
    | unconfirmed batches are cancelled by NOWPayments after about an hour.
    | "enabled" must be true before anything is sent. The IPN secret is the
    | same one the deposit callbacks use.
    */
    'providers' => [
        'nowpayments' => [
            'enabled' => (bool) env('NOWPAYMENTS_PAYOUTS_ENABLED', false),
            'environment' => env('NOWPAYMENTS_ENVIRONMENT', 'sandbox'),
            'api_key' => env('NOWPAYMENTS_API_KEY'),
            'email' => env('NOWPAYMENTS_PAYOUT_EMAIL'),
            'password' => env('NOWPAYMENTS_PAYOUT_PASSWORD'),
            'ipn_secret' => env('NOWPAYMENTS_IPN_SECRET'),
            'base_url' => env('NOWPAYMENTS_BASE_URL'),
            'timeout_seconds' => (int) env('NOWPAYMENTS_PAYOUT_TIMEOUT_SECONDS', 20),
            // Most requests in one batch.
            'max_batch' => (int) env('NOWPAYMENTS_PAYOUT_MAX_BATCH', 50),
        ],
    ],

    // payouts:check-provider asks the provider about sent batches at most
    // this often. A batch nobody confirmed is treated as cancelled after
    // unverified_expire_minutes (NOWPayments cancels it after about 60).
    'provider_checks' => [
        'recheck_minutes' => (int) env('PAYOUT_PROVIDER_RECHECK_MINUTES', 5),
        'unverified_expire_minutes' => (int) env('PAYOUT_PROVIDER_UNVERIFIED_EXPIRE_MINUTES', 90),
    ],

    // A claim older than this can be taken over by another staff member,
    // so a request never stays stuck behind someone who walked away.
    'claim_timeout_minutes' => (int) env('PAYOUT_CLAIM_TIMEOUT_MINUTES', 30),
];
