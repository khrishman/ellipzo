<?php

use App\Http\Controllers\AccountRestrictedController;
use App\Http\Controllers\Advertise\AdvertiseOverviewController;
use App\Http\Controllers\Advertise\CampaignController;
use App\Http\Controllers\Advertise\DepositController;
use App\Http\Controllers\Advertise\SubmissionReviewController;
use App\Http\Controllers\Advertise\WorkerListController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Earn\MySubmissionsController;
use App\Http\Controllers\Earn\OfferwallController;
use App\Http\Controllers\Earn\ProofImageController;
use App\Http\Controllers\Earn\TaskController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\LegalAcceptanceController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\Notification\NotificationController;
use App\Http\Controllers\Payment\NowPaymentsIpnController;
use App\Http\Controllers\Payment\NowPaymentsPayoutIpnController;
use App\Http\Controllers\Payment\OfferwallPostbackController;
use App\Http\Controllers\Payment\OnlineDepositReturnController;
use App\Http\Controllers\Payment\StripeWebhookController;
use App\Http\Controllers\PublicPageController;
use App\Http\Controllers\Referral\ReferralController;
use App\Http\Controllers\Settings\NotificationPreferenceController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Support\SupportTicketController;
use App\Http\Controllers\Wallet\TransactionHistoryController;
use App\Http\Controllers\Wallet\WithdrawalController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('public/welcome', [
        'laravelVersion' => app()->version(),
        'phpVersion' => PHP_VERSION,
    ]);
})->name('home');

Route::get('/how-it-works', [PublicPageController::class, 'howItWorks'])->name('how-it-works');

Route::get('/earn', [PublicPageController::class, 'earn'])->name('earn');

Route::get('/advertise', [AdvertiseOverviewController::class, 'landing'])->name('advertise');

Route::get('/help', [HelpController::class, 'show'])->name('help');

Route::get('/legal/{document}', [LegalController::class, 'show'])->name('legal.show');

// Invite links: remember the code, then send the visitor to sign up.
Route::get('/r/{code}', [ReferralController::class, 'visit'])
    ->middleware('throttle:60,1')
    ->name('referrals.visit');

// Where eSewa and Khalti send an advertiser back after an online payment.
// No sign-in needed: the visit only triggers a server-to-server check with
// the gateway (see OnlineDepositReturnController).
Route::get('/payments/deposits/{deposit}/{outcome}', OnlineDepositReturnController::class)
    ->whereIn('outcome', ['success', 'failure'])
    ->middleware('throttle:30,1')
    ->name('deposits.online.return');

// NOWPayments' signed payment callback. It only triggers the same
// server-to-server status check (see NowPaymentsIpnController), so it
// needs no sign-in; it has no CSRF token because NOWPayments posts it.
Route::post('/payments/nowpayments/ipn', NowPaymentsIpnController::class)
    ->withoutMiddleware(ValidateCsrfToken::class)
    ->middleware('throttle:120,1')
    ->name('payments.nowpayments.ipn');

// NOWPayments' signed payout callback (see NowPaymentsPayoutIpnController).
Route::post('/payments/nowpayments/payout-ipn', NowPaymentsPayoutIpnController::class)
    ->withoutMiddleware(ValidateCsrfToken::class)
    ->middleware('throttle:120,1')
    ->name('payments.nowpayments.payout-ipn');

// Offerwall postbacks (surveys and offers). Signed by each provider; see
// OfferwallPostbackController. GET because that is how offerwalls call.
Route::get('/postbacks/offerwalls/{provider}', OfferwallPostbackController::class)
    ->where('provider', '[a-z0-9-]{1,40}')
    ->middleware('throttle:600,1')
    ->name('postbacks.offerwalls');

// Stripe's signed webhook for card deposits: checkout results, refunds and
// chargebacks. Like the NOWPayments callback it only triggers server-to-
// server checks (see StripeWebhookController).
Route::post('/payments/stripe/webhook', StripeWebhookController::class)
    ->withoutMiddleware(ValidateCsrfToken::class)
    ->middleware('throttle:300,1')
    ->name('payments.stripe.webhook');

// Order matters: auth -> account-status restriction -> email verification,
// so a suspended/closed user gets the restriction response even if they
// are also unverified - verified via reflection on the live middleware
// priority list (see bootstrap/app.php), not assumed from declaration
// order alone.
Route::middleware(['auth', 'account.protected', 'verified'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'show'])->name('dashboard');

    // Accept updated terms / privacy policy (kept off /legal/{document},
    // which would otherwise match "accept" as a document slug).
    Route::get('/legal-acceptance', [LegalAcceptanceController::class, 'show'])->name('legal.acceptance.show');
    Route::post('/legal-acceptance', [LegalAcceptanceController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('legal.acceptance.store');

    Route::get('/transactions', [TransactionHistoryController::class, 'show'])->name('transactions.index');

    // Earn: the worker's task list, task pages and their own submissions.
    Route::get('/tasks', [TaskController::class, 'index'])->name('tasks.index');
    Route::get('/earn/offers', [OfferwallController::class, 'index'])->name('earn.offers');
    Route::get('/tasks/{campaign}', [TaskController::class, 'show'])->name('tasks.show');
    Route::post('/tasks/{campaign}/submissions', [TaskController::class, 'submit'])
        ->middleware('throttle:20,1')
        ->name('tasks.submit');
    Route::post('/tasks/{campaign}/submissions/resubmit', [TaskController::class, 'resubmit'])
        ->middleware('throttle:20,1')
        ->name('tasks.resubmit');
    Route::get('/submissions', [MySubmissionsController::class, 'index'])->name('submissions.index');

    // Screenshot proof: only the worker who sent it, the campaign's
    // advertiser and submission moderators can open it (404 for anyone else).
    Route::get('/proof-images/{image}', ProofImageController::class)->name('proof-images.show');

    // Advertise: an advertiser's own campaigns and the submissions to review.
    // Campaign and submission routes answer 404 for anyone but the owner.
    Route::prefix('advertise')->name('advertise.')->group(function () {
        Route::get('/overview', [AdvertiseOverviewController::class, 'show'])->name('overview');

        Route::get('/campaigns', [CampaignController::class, 'index'])->name('campaigns.index');
        Route::get('/campaigns/create', [CampaignController::class, 'create'])->name('campaigns.create');
        Route::post('/campaigns', [CampaignController::class, 'store'])->middleware('throttle:20,1')->name('campaigns.store');
        Route::get('/campaigns/{campaign}', [CampaignController::class, 'show'])->name('campaigns.show');
        Route::get('/campaigns/{campaign}/edit', [CampaignController::class, 'edit'])->name('campaigns.edit');
        Route::patch('/campaigns/{campaign}', [CampaignController::class, 'update'])->name('campaigns.update');
        Route::post('/campaigns/{campaign}/submit', [CampaignController::class, 'submit'])->name('campaigns.submit');
        Route::post('/campaigns/{campaign}/pause', [CampaignController::class, 'pause'])->name('campaigns.pause');
        Route::post('/campaigns/{campaign}/resume', [CampaignController::class, 'resume'])->name('campaigns.resume');
        Route::post('/campaigns/{campaign}/finish', [CampaignController::class, 'finish'])->name('campaigns.finish');
        Route::get('/campaigns/{campaign}/change', [CampaignController::class, 'editLive'])->name('campaigns.live.edit');
        Route::patch('/campaigns/{campaign}/live', [CampaignController::class, 'updateLive'])->middleware('throttle:20,1')->name('campaigns.live.update');
        Route::get('/campaigns/{campaign}/submissions.csv', [CampaignController::class, 'exportSubmissions'])->middleware('throttle:20,1')->name('campaigns.submissions.export');
        Route::post('/campaigns/{campaign}/duplicate', [CampaignController::class, 'duplicate'])->middleware('throttle:20,1')->name('campaigns.duplicate');

        // Workers: an advertiser's blocked and favourite workers, added
        // from a submission to one of their own campaigns.
        Route::get('/workers', [WorkerListController::class, 'index'])->name('workers.index');
        Route::post('/submissions/{submission}/worker-list', [WorkerListController::class, 'store'])->middleware('throttle:60,1')->name('workers.store');
        Route::delete('/workers/{entry}', [WorkerListController::class, 'destroy'])->name('workers.destroy');

        // Funds: add money online (eSewa / Khalti checkout) or by manual
        // deposit (staff confirm it), and see deposit history. Deposit
        // routes answer 404 for anyone but the owner.
        Route::get('/funds', [DepositController::class, 'index'])->name('funds.index');
        Route::post('/funds/deposits', [DepositController::class, 'store'])->middleware('throttle:10,1')->name('funds.store');
        Route::post('/funds/online', [DepositController::class, 'startOnline'])->middleware('throttle:10,1')->name('funds.online');
        Route::get('/funds/deposits/{deposit}/pay', [DepositController::class, 'pay'])->middleware('throttle:20,1')->name('funds.pay');
        Route::post('/funds/deposits/{deposit}/check', [DepositController::class, 'check'])->middleware('throttle:6,1')->name('funds.check');
        Route::post('/funds/deposits/{deposit}/cancel', [DepositController::class, 'cancel'])->middleware('throttle:10,1')->name('funds.cancel');

        Route::get('/reviews', [SubmissionReviewController::class, 'index'])->name('reviews.index');
        Route::post('/submissions/bulk', [SubmissionReviewController::class, 'bulk'])->middleware('throttle:20,1')->name('submissions.bulk');
        Route::post('/submissions/{submission}/approve', [SubmissionReviewController::class, 'approve'])->name('submissions.approve');
        Route::post('/submissions/{submission}/reject', [SubmissionReviewController::class, 'reject'])->name('submissions.reject');
        Route::post('/submissions/{submission}/revise', [SubmissionReviewController::class, 'revise'])->name('submissions.revise');
    });

    Route::get('/withdrawals', [WithdrawalController::class, 'index'])->name('withdrawals.index');
    Route::post('/withdrawals', [WithdrawalController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('withdrawals.store');
    Route::post('/withdrawals/{withdrawal}/cancel', [WithdrawalController::class, 'cancel'])
        ->middleware('throttle:10,1')
        ->name('withdrawals.cancel');

    Route::get('/referrals', [ReferralController::class, 'index'])->name('referrals.index');

    // Support: the user's own requests. Ticket routes answer 404 for
    // anyone but the owner.
    Route::get('/support', [SupportTicketController::class, 'index'])->name('support.index');
    Route::get('/support/new', [SupportTicketController::class, 'create'])->name('support.create');
    Route::post('/support', [SupportTicketController::class, 'store'])->middleware('throttle:5,1')->name('support.store');
    Route::get('/support/{ticket}', [SupportTicketController::class, 'show'])->name('support.show');
    Route::post('/support/{ticket}/reply', [SupportTicketController::class, 'reply'])->middleware('throttle:20,1')->name('support.reply');
    Route::post('/support/{ticket}/close', [SupportTicketController::class, 'close'])->middleware('throttle:20,1')->name('support.close');
    Route::get('/support/{ticket}/messages/{message}/attachment', [SupportTicketController::class, 'attachment'])->name('support.attachment');

    // Notifications: the user's own notices, and which ones also come by email.
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
    Route::post('/notifications/{notification}/open', [NotificationController::class, 'open'])
        ->whereUuid('notification')
        ->name('notifications.open');
    Route::get('/settings/notifications', [NotificationPreferenceController::class, 'edit'])->name('settings.notifications.edit');
    Route::patch('/settings/notifications', [NotificationPreferenceController::class, 'update'])->name('settings.notifications.update');

    // Two-step login (authenticator app) and recovery codes.
    Route::get('/settings/security', [SecurityController::class, 'show'])->name('settings.security.show');
    Route::post('/settings/security/two-factor', [SecurityController::class, 'start'])->middleware('throttle:10,1')->name('settings.security.two-factor.start');
    Route::post('/settings/security/two-factor/confirm', [SecurityController::class, 'confirm'])->middleware('throttle:10,1')->name('settings.security.two-factor.confirm');
    Route::post('/settings/security/two-factor/recovery-codes', [SecurityController::class, 'regenerate'])->middleware('throttle:10,1')->name('settings.security.two-factor.recovery-codes');
    Route::delete('/settings/security/two-factor', [SecurityController::class, 'destroy'])->middleware('throttle:10,1')->name('settings.security.two-factor.destroy');

    Route::get('/settings/profile', [ProfileController::class, 'edit'])->name('settings.profile.edit');
    Route::patch('/settings/profile', [ProfileController::class, 'update'])->name('settings.profile.update');
});

// Deliberately outside the 'account.protected' middleware above - gating
// this page with the same middleware that redirects here would create a
// redirect loop. Restricted users must be able to reach it, so it's
// 'auth' only.
Route::get('/account/restricted', [AccountRestrictedController::class, 'show'])
    ->middleware('auth')
    ->name('account.restricted');

require __DIR__.'/auth.php';
require __DIR__.'/admin.php';
