<?php

/*
 * Referral program settings.
 *
 * A user who signs up through someone's invite link becomes their
 * referral. The referrer then earns commission_percent of the reward on
 * each of that friend's approved tasks, for commission_days after the
 * friend signs up (0 = no end date). The commission is paid when the
 * friend's reward finishes its hold period, out of Ellipzo's platform
 * fee on that same task and never more than that fee, so the friend's
 * reward is never touched and Ellipzo never pays out more than it
 * earned. Tasks with no platform fee pay no commission.
 *
 * commission_percent is a decimal string with up to two decimals
 * (5 = 5%, 2.5 = 2.5%, 0 turns commission off for new sign-ups).
 * The rate and end date are fixed for each friend when they sign up.
 */
return [
    'enabled' => (bool) env('REFERRAL_ENABLED', true),

    'commission_percent' => env('REFERRAL_COMMISSION_PERCENT', '5'),
    'commission_days' => (int) env('REFERRAL_COMMISSION_DAYS', 365),

    // How long an invite link is remembered in the visitor's browser.
    'cookie_days' => (int) env('REFERRAL_COOKIE_DAYS', 30),

    // Most new referrals one code can pick up in 24 hours. Sign-ups past
    // the limit still create an account, just without the referral.
    'daily_signup_limit' => (int) env('REFERRAL_DAILY_SIGNUP_LIMIT', 25),
];
