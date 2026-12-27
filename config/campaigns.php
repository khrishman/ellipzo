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
];
