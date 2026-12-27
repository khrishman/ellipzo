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
*/

return [
    'methods' => [
        'esewa' => [
            'label' => 'eSewa',
            'mode' => 'manual',
            'enabled' => (bool) env('PAYOUT_ESEWA_ENABLED', true),
            'destination_label' => 'eSewa ID (mobile number)',
            'destination_pattern' => '/^9[678]\d{8}$/',
            'payout_currency' => 'NPR',
        ],
        'khalti' => [
            'label' => 'Khalti',
            'mode' => 'manual',
            'enabled' => (bool) env('PAYOUT_KHALTI_ENABLED', true),
            'destination_label' => 'Khalti ID (mobile number)',
            'destination_pattern' => '/^9[678]\d{8}$/',
            'payout_currency' => 'NPR',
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
