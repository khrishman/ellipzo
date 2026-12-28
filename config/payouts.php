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
        ],
    ],

    'limits' => [
        'minimum' => env('PAYOUT_MINIMUM_USD', '1.00'),
        'maximum_per_request' => env('PAYOUT_MAXIMUM_USD', '100.00'),
        'daily' => env('PAYOUT_DAILY_LIMIT_USD', '100.00'),
        'rolling_30_days' => env('PAYOUT_30_DAY_LIMIT_USD', '500.00'),
    ],

    // A claim older than this can be taken over by another staff member,
    // so a request never stays stuck behind someone who walked away.
    'claim_timeout_minutes' => (int) env('PAYOUT_CLAIM_TIMEOUT_MINUTES', 30),
];
