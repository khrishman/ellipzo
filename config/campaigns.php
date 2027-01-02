<?php

/*
 * Campaign and task settings. Amounts are USD decimal strings, matching
 * the ledger's currency. The hold periods follow the Ellipzo wallet and
 * payout plan: an approved task reward stays in earning_pending for
 * hold_days (new_account_hold_days if the worker's account is younger
 * than new_account_age_days when the reward is approved).
 */
return [
    'hold_days' => (int) env('CAMPAIGN_HOLD_DAYS', 7),
    'new_account_hold_days' => (int) env('CAMPAIGN_NEW_ACCOUNT_HOLD_DAYS', 14),
    'new_account_age_days' => (int) env('CAMPAIGN_NEW_ACCOUNT_AGE_DAYS', 30),

    'min_reward' => env('CAMPAIGN_MIN_REWARD', '0.01'),
    'max_reward' => env('CAMPAIGN_MAX_REWARD', '100'),
    'max_slots' => (int) env('CAMPAIGN_MAX_SLOTS', 100000),

    /*
     * Ellipzo's platform fee on approved tasks, posted to the platform_fee
     * ledger account. platform_fee_percent is a decimal string with up to
     * two decimals (10 = 10%, 7.5 = 7.5%, 0 turns the fee off).
     *
     * platform_fee_mode decides who pays it:
     *   on_top       the advertiser pays reward + fee per approved task and
     *                the worker gets the full reward they were shown.
     *   from_reward  the advertiser pays the reward and the fee comes out
     *                of it, so the worker gets reward - fee.
     *
     * A campaign keeps the rate and mode it was sent for review with, so
     * changing these only affects campaigns submitted afterwards.
     */
    'platform_fee_percent' => env('CAMPAIGN_PLATFORM_FEE_PERCENT', '10'),
    'platform_fee_mode' => env('CAMPAIGN_PLATFORM_FEE_MODE', 'on_top'),

    /*
     * Live campaigns: an advertiser can add at most this many slots at a
     * time (each top-up also stays within max_slots in total).
     */
    'max_top_up_slots' => (int) env('CAMPAIGN_MAX_TOP_UP_SLOTS', 10000),

    /*
     * Worker levels. A worker reaches a level once they have at least
     * `approved` approved tasks and at least `approval_rate` percent of
     * their reviewed tasks approved (approved / (approved + rejected)).
     * Level 0 is everyone's starting level. Advertisers can limit a
     * campaign to a minimum level.
     */
    'worker_levels' => [
        1 => ['approved' => 10, 'approval_rate' => 80],
        2 => ['approved' => 50, 'approval_rate' => 90],
        3 => ['approved' => 200, 'approval_rate' => 95],
    ],
];
