<?php

use App\Domain\Wallet\Gateways\EsewaGateway;
use App\Domain\Wallet\Gateways\KhaltiGateway;
use App\Domain\Wallet\Gateways\NowPaymentsGateway;
use App\Domain\Wallet\Gateways\StripeCheckoutGateway;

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
| countries / except_countries limit where a method is offered (a list or
| a comma-separated string of ISO country codes; empty "countries" means
| every country). The advertiser's country must also have deposits and
| advertising switched on in country settings.
|
| Crypto methods (network set): "account" is Ellipzo's own wallet address
| on that network, checked when config loads; the manual reference is the
| transaction hash. usd_pegged methods (USDT, USDC) are credited one USD
| per coin with no exchange rate, and amounts and limits are in the coin.
| Online crypto goes through NOWPayments: gateway_currency is NOWPayments'
| code for the coin on that network. Off until the merchant account is
| approved and its keys are set below.
|
| Card payments ("card" => true) go through the card provider named by
| DEPOSIT_CARD_PROVIDER (see card_providers below). The advertiser pays on
| the provider's own checkout page (card, Apple Pay, Google Pay) in USD and
| is credited one USD per dollar. Off until the provider account is live
| and its keys are set: DEPOSIT_CARD_ONLINE=true. Refunds and chargebacks
| on a credited card payment are taken back from the advertising balance
| (see DepositReturnService).
|
*/

/*
| Card providers Ellipzo can use, by name. Each class implements
| RefundableDepositGateway, so another provider (for example a Nepali
| bank's card gateway) only needs a new class added here.
*/
$cardProviders = [
    'stripe' => StripeCheckoutGateway::class,
];

$cryptoCountries = env('DEPOSIT_CRYPTO_COUNTRIES', '');
$cryptoExceptCountries = env('DEPOSIT_CRYPTO_EXCEPT_COUNTRIES', 'NP');

return [
    'card_providers' => $cardProviders,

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
            'countries' => env('DEPOSIT_ESEWA_COUNTRIES', 'NP'),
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
            'countries' => env('DEPOSIT_KHALTI_COUNTRIES', 'NP'),
        ],

        'usdt-trc20' => [
            'label' => 'USDT (TRC20)',
            'enabled' => (bool) env('DEPOSIT_USDT_TRC20_ENABLED', true),
            'manual' => (bool) env('DEPOSIT_USDT_TRC20_MANUAL', true),
            'online' => (bool) env('DEPOSIT_USDT_TRC20_ONLINE', false),
            'gateway' => NowPaymentsGateway::class,
            'gateway_currency' => env('DEPOSIT_USDT_TRC20_NOWPAYMENTS_CODE', 'usdttrc20'),
            'currency' => 'USDT',
            'network' => 'trc20',
            'usd_pegged' => true,
            'account' => env('DEPOSIT_USDT_TRC20_ADDRESS'),
            'account_name' => 'Ellipzo',
            'reference_label' => 'Transaction hash (TxID)',
            'countries' => $cryptoCountries,
            'except_countries' => $cryptoExceptCountries,
            'minimum' => env('DEPOSIT_CRYPTO_MINIMUM', '10'),
            'maximum_per_request' => env('DEPOSIT_CRYPTO_MAXIMUM', '5000'),
        ],
        'usdt-bep20' => [
            'label' => 'USDT (BEP20)',
            'enabled' => (bool) env('DEPOSIT_USDT_BEP20_ENABLED', true),
            'manual' => (bool) env('DEPOSIT_USDT_BEP20_MANUAL', true),
            'online' => (bool) env('DEPOSIT_USDT_BEP20_ONLINE', false),
            'gateway' => NowPaymentsGateway::class,
            'gateway_currency' => env('DEPOSIT_USDT_BEP20_NOWPAYMENTS_CODE', 'usdtbsc'),
            'currency' => 'USDT',
            'network' => 'bep20',
            'usd_pegged' => true,
            'account' => env('DEPOSIT_USDT_BEP20_ADDRESS'),
            'account_name' => 'Ellipzo',
            'reference_label' => 'Transaction hash (TxID)',
            'countries' => $cryptoCountries,
            'except_countries' => $cryptoExceptCountries,
            'minimum' => env('DEPOSIT_CRYPTO_MINIMUM', '10'),
            'maximum_per_request' => env('DEPOSIT_CRYPTO_MAXIMUM', '5000'),
        ],
        'usdc-sol' => [
            'label' => 'USDC (Solana)',
            'enabled' => (bool) env('DEPOSIT_USDC_SOL_ENABLED', true),
            'manual' => (bool) env('DEPOSIT_USDC_SOL_MANUAL', true),
            'online' => (bool) env('DEPOSIT_USDC_SOL_ONLINE', false),
            'gateway' => NowPaymentsGateway::class,
            'gateway_currency' => env('DEPOSIT_USDC_SOL_NOWPAYMENTS_CODE', 'usdcsol'),
            'currency' => 'USDC',
            'network' => 'solana',
            'usd_pegged' => true,
            'account' => env('DEPOSIT_USDC_SOL_ADDRESS'),
            'account_name' => 'Ellipzo',
            'reference_label' => 'Transaction signature (TxID)',
            'countries' => $cryptoCountries,
            'except_countries' => $cryptoExceptCountries,
            'minimum' => env('DEPOSIT_CRYPTO_MINIMUM', '10'),
            'maximum_per_request' => env('DEPOSIT_CRYPTO_MAXIMUM', '5000'),
        ],

        'card' => [
            'label' => 'Card, Apple Pay or Google Pay',
            'enabled' => (bool) env('DEPOSIT_CARD_ENABLED', true),
            'manual' => false,
            'online' => (bool) env('DEPOSIT_CARD_ONLINE', false),
            'card' => true,
            'gateway' => $cardProviders[env('DEPOSIT_CARD_PROVIDER', 'stripe')] ?? null,
            'currency' => 'USD',
            'usd_pegged' => true,
            'account' => null,
            'account_name' => 'Ellipzo',
            'reference_label' => 'Payment ID',
            'countries' => env('DEPOSIT_CARD_COUNTRIES', ''),
            'except_countries' => env('DEPOSIT_CARD_EXCEPT_COUNTRIES', ''),
            // Timebucks takes card deposits from $20.
            'minimum' => env('DEPOSIT_CARD_MINIMUM', '20'),
            'maximum_per_request' => env('DEPOSIT_CARD_MAXIMUM', '2000'),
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

        // NOWPayments: environment is sandbox or live (a sandbox account
        // is separate, at account-sandbox.nowpayments.io). The IPN secret
        // signs payment callbacks; without it no callback is asked for and
        // the schedule's checks alone pick payments up.
        'nowpayments' => [
            'environment' => env('NOWPAYMENTS_ENVIRONMENT', 'sandbox'),
            'api_key' => env('NOWPAYMENTS_API_KEY'),
            'ipn_secret' => env('NOWPAYMENTS_IPN_SECRET'),
            'base_url' => env('NOWPAYMENTS_BASE_URL'),
        ],

        // Stripe Checkout for card deposits. secret_key starts sk_test_
        // (test mode, never used when APP_ENV=production) or sk_live_.
        // webhook_secret (whsec_...) is the signing secret of the webhook
        // endpoint added in the Stripe dashboard for
        // https://<your domain>/payments/stripe/webhook; without it no
        // webhook is accepted and the schedule's checks alone pick payments
        // up (refunds and chargebacks then wait for deposits:collect-returns).
        'stripe' => [
            'secret_key' => env('STRIPE_SECRET_KEY'),
            'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
            'webhook_tolerance_seconds' => (int) env('STRIPE_WEBHOOK_TOLERANCE_SECONDS', 300),
            'statement_descriptor_suffix' => env('STRIPE_STATEMENT_DESCRIPTOR_SUFFIX', 'ELLIPZO ADS'),
            'api_version' => env('STRIPE_API_VERSION'),
            'base_url' => env('STRIPE_BASE_URL'),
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

    // Refunds and chargebacks on card deposits. deposits:collect-returns
    // asks the card provider again about card deposits credited within
    // recheck_days (catching any webhook that never arrived) and takes
    // whatever is still owed from advertising balances that have money
    // again. An advertiser with any chargeback, or money still owed, can't
    // start a new card payment.
    'returns' => [
        'recheck_days' => (int) env('DEPOSIT_RETURNS_RECHECK_DAYS', 120),
    ],
];
