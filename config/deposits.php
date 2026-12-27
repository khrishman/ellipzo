<?php

/*
|--------------------------------------------------------------------------
| Deposit methods and limits
|--------------------------------------------------------------------------
|
| How advertisers add money to their advertising balance.
|
| "manual": the advertiser sends money to Ellipzo's own wallet account
| (account below) and types the wallet's transaction ID. Finance staff
| check the merchant wallet, then approve or reject the request. A manual
| method is only offered once its account is set, because the advertiser
| needs to know where to send the money.
|
| "automatic": paid through a provider integration. It needs a "gateway"
| class implementing App\Domain\Wallet\Contracts\DepositGateway. No gateway
| exists yet, so an automatic method is never offered until one is built.
|
| The key is also used for the provider clearing account
| (deposit-<key>), so keep it stable once a deposit has been made with it.
|
| reference_pattern is a PCRE checked against the transaction ID after
| trimming. Amounts are in the method's currency (NPR for eSewa and
| Khalti); the ledger stays USD, so staff approve with an exchange rate.
|
| All limits are placeholders until finalised.
|
*/

return [
    'methods' => [
        'esewa' => [
            'label' => 'eSewa',
            'mode' => 'manual',
            'enabled' => (bool) env('DEPOSIT_ESEWA_ENABLED', true),
            'currency' => 'NPR',
            'account' => env('DEPOSIT_ESEWA_ACCOUNT'),
            'account_name' => env('DEPOSIT_ESEWA_ACCOUNT_NAME', 'Ellipzo'),
            'reference_label' => 'eSewa transaction ID',
            'reference_pattern' => '/^[A-Za-z0-9-]{6,40}$/',
        ],
        'khalti' => [
            'label' => 'Khalti',
            'mode' => 'manual',
            'enabled' => (bool) env('DEPOSIT_KHALTI_ENABLED', true),
            'currency' => 'NPR',
            'account' => env('DEPOSIT_KHALTI_ACCOUNT'),
            'account_name' => env('DEPOSIT_KHALTI_ACCOUNT_NAME', 'Ellipzo'),
            'reference_label' => 'Khalti transaction ID',
            'reference_pattern' => '/^[A-Za-z0-9-]{6,40}$/',
        ],
    ],

    // NPR per 1 USD used when staff approve a deposit without typing a
    // rate of their own. Leave empty to make staff enter it every time.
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
];
