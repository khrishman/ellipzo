<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The public Help page. The numbers in its answers come from config, so
 * the page never says something different from what the site does.
 */
final class HelpController extends Controller
{
    public function show(Request $request): Response
    {
        return Inertia::render('public/help', [
            'facts' => [
                'holdDays' => (int) config('campaigns.hold_days', 7),
                'newAccountHoldDays' => (int) config('campaigns.new_account_hold_days', 14),
                'newAccountAgeDays' => (int) config('campaigns.new_account_age_days', 30),
                'payoutMinimumUsd' => (string) config('payouts.limits.minimum', '1.00'),
                'reopenDays' => (int) config('support.reopen_days', 7),
            ],
            'signedIn' => $request->user() !== null,
        ]);
    }
}
