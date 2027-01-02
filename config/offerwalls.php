<?php

use App\Domain\Offerwall\Providers\LootablyProvider;

/*
|--------------------------------------------------------------------------
| Offerwalls and surveys
|--------------------------------------------------------------------------
|
| Timebucks' main ways to earn besides tasks: an outside offerwall shows
| surveys, app installs and sign-up offers inside Ellipzo, pays Ellipzo
| for each one a worker completes, and tells Ellipzo with a signed
| postback. Ellipzo then credits the worker's reward to earning_pending,
| where it is held like a task reward before it can be withdrawn.
|
| Each provider is off until its placement is set up and enabled:
|   wall_url        - the offerwall link from the provider's dashboard,
|                     with {USER_ID} where the worker's id goes
|   postback_secret - the secret that signs its postbacks
| Its postback URL, entered in the provider's dashboard, is
| https://<your domain>/postbacks/offerwalls/<provider key> with the
| parameters listed for that provider below.
|
| The worker's reward is what the provider's postback says (set the
| reward in the provider's dashboard), capped at max_user_share_percent of
| what Ellipzo earns on the offer, so Ellipzo never pays out more than it
| receives. The rest goes to Ellipzo's platform fee.
|
*/

return [
    'providers' => [
        // Lootably (lootably.com): offers and surveys. Postback URL:
        // /postbacks/offerwalls/lootably?user_id={userID}&transaction_id={transactionID}&ip={ip}&revenue={revenue}&reward={currencyReward}&status={status}&offer_name={offerName}&hash={hash}
        // Set the placement currency so {currencyReward} is the worker's
        // reward in USD.
        'lootably' => [
            'label' => 'Offers and surveys (Lootably)',
            'class' => LootablyProvider::class,
            'enabled' => (bool) env('OFFERWALL_LOOTABLY_ENABLED', false),
            'wall_url' => env('OFFERWALL_LOOTABLY_WALL_URL'),
            'postback_secret' => env('OFFERWALL_LOOTABLY_POSTBACK_SECRET'),
        ],
    ],

    'max_user_share_percent' => (int) env('OFFERWALL_MAX_USER_SHARE_PERCENT', 80),

    // Offer rewards wait this long in earning_pending before they can be
    // withdrawn, so a provider reversal can still be taken back. Accounts
    // younger than new_account_days wait new_account_hold_days.
    'hold_days' => (int) env('OFFERWALL_HOLD_DAYS', 14),
    'new_account_hold_days' => (int) env('OFFERWALL_NEW_ACCOUNT_HOLD_DAYS', 30),
    'new_account_days' => (int) env('OFFERWALL_NEW_ACCOUNT_DAYS', 30),

    // One offer can't pay a worker more than this (USD).
    'max_reward_usd' => env('OFFERWALL_MAX_REWARD_USD', '50.00'),
];
