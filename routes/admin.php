<?php

use App\Http\Controllers\Admin\AdminLedgerController;
use App\Http\Controllers\Admin\AdminOverviewController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\CampaignModerationController;
use App\Http\Controllers\Admin\DepositQueueController;
use App\Http\Controllers\Admin\ExportController;
use App\Http\Controllers\Admin\PayoutQueueController;
use App\Http\Controllers\Admin\PlatformSettingsController;
use App\Http\Controllers\Admin\ReferralAdminController;
use App\Http\Controllers\Admin\RiskReviewController;
use App\Http\Controllers\Admin\SiteNoticeController;
use App\Http\Controllers\Admin\StaffAccessController;
use App\Http\Controllers\Admin\SubmissionModerationController;
use App\Http\Controllers\Admin\SupportQueueController;
use App\Http\Controllers\Admin\UserManagementController;
use Illuminate\Support\Facades\Route;

// Every route below requires a verified, authenticated, non-restricted
// session plus its own specific permission - there is no shared "is
// staff" gate. A normal authenticated user reaches the permission
// middleware and gets a 403; they never reach a controller. A
// suspended/closed staff member is blocked by 'account.protected' before
// 'verified' or any permission check ever runs, regardless of what
// Spatie permissions they still hold.
// 'staff.two_factor' only sends staff without two-step login to
// Settings > Security, and only while TWO_FACTOR_REQUIRED_FOR_STAFF is on.
Route::middleware(['auth', 'account.protected', 'verified', 'staff.two_factor'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [AdminOverviewController::class, 'show'])
        ->middleware('permission:admin.overview.view')
        ->name('overview');

    // CSV exports: each download re-checks its own permission
    // (CsvExports::catalog) and is written to the audit log.
    Route::get('/exports', [ExportController::class, 'index'])
        ->middleware('permission:admin.overview.view')
        ->name('exports.index');
    Route::get('/exports/{type}', [ExportController::class, 'download'])
        ->middleware(['permission:admin.overview.view', 'throttle:20,1'])
        ->where('type', '[a-z]+')
        ->name('exports.download');

    // Site-wide notices (banner for every signed-in user).
    Route::get('/notices', [SiteNoticeController::class, 'index'])
        ->middleware('permission:settings.manage')
        ->name('notices.index');
    Route::post('/notices', [SiteNoticeController::class, 'store'])
        ->middleware(['permission:settings.manage', 'throttle:20,1'])
        ->name('notices.store');
    Route::post('/notices/{notice}/end', [SiteNoticeController::class, 'end'])
        ->middleware('permission:settings.manage')
        ->name('notices.end');

    Route::get('/staff-access', [StaffAccessController::class, 'show'])
        ->middleware('permission:staff.view')
        ->name('staff-access.show');

    // Read-only only: no POST/PATCH/DELETE route exists anywhere for the
    // ledger explorer. permission:ledger.view runs before route-model
    // binding resolves {ledgerTransaction} (verified via reflection on the
    // live middleware priority list - see AdminLedgerController's own
    // docblock), so an unauthorized request gets 403 without ever
    // revealing whether the requested ID exists.
    Route::get('/ledger', [AdminLedgerController::class, 'index'])
        ->middleware('permission:ledger.view')
        ->name('ledger.index');

    Route::get('/ledger/{ledgerTransaction}', [AdminLedgerController::class, 'show'])
        ->middleware('permission:ledger.view')
        ->name('ledger.show');

    // Order matters: permission authorization must run before the
    // throttle, so an unauthorized attempt is always rejected as 403
    // rather than ever counting against - or being blocked by - the rate
    // limit. Verified from Laravel's own middleware-priority source: this
    // pair isn't reordered relative to each other because 'auth' (which
    // the throttle's own priority position already sits behind) is the
    // only priority-listed middleware ahead of it here.
    // Campaign review: campaigns.moderate for every route, re-checked by
    // CampaignService. Submission review: submissions.moderate, re-checked
    // by SubmissionService.
    Route::get('/campaigns', [CampaignModerationController::class, 'index'])
        ->middleware('permission:campaigns.moderate')
        ->name('campaigns.index');
    Route::get('/campaigns/{campaign}', [CampaignModerationController::class, 'show'])
        ->middleware('permission:campaigns.moderate')
        ->name('campaigns.show');
    Route::post('/campaigns/{campaign}/approve', [CampaignModerationController::class, 'approve'])
        ->middleware('permission:campaigns.moderate')
        ->name('campaigns.approve');
    Route::post('/campaigns/{campaign}/reject', [CampaignModerationController::class, 'reject'])
        ->middleware('permission:campaigns.moderate')
        ->name('campaigns.reject');

    Route::get('/submissions', [SubmissionModerationController::class, 'index'])
        ->middleware('permission:submissions.moderate')
        ->name('submissions.index');
    Route::post('/submissions/bulk', [SubmissionModerationController::class, 'bulk'])
        ->middleware(['permission:submissions.moderate', 'throttle:20,1'])
        ->name('submissions.bulk');
    Route::post('/submissions/{submission}/approve', [SubmissionModerationController::class, 'approve'])
        ->middleware('permission:submissions.moderate')
        ->name('submissions.approve');
    Route::post('/submissions/{submission}/reject', [SubmissionModerationController::class, 'reject'])
        ->middleware('permission:submissions.moderate')
        ->name('submissions.reject');
    Route::post('/submissions/{submission}/revise', [SubmissionModerationController::class, 'revise'])
        ->middleware('permission:submissions.moderate')
        ->name('submissions.revise');

    Route::get('/payouts', [PayoutQueueController::class, 'index'])
        ->middleware('permission:withdrawals.review')
        ->name('payouts.index');

    Route::post('/payouts/{withdrawal}/claim', [PayoutQueueController::class, 'claim'])
        ->middleware('permission:withdrawals.approve')
        ->name('payouts.claim');

    Route::post('/payouts/{withdrawal}/paid', [PayoutQueueController::class, 'markPaid'])
        ->middleware('permission:withdrawals.approve')
        ->name('payouts.paid');

    Route::post('/payouts/{withdrawal}/reject', [PayoutQueueController::class, 'reject'])
        ->middleware('permission:withdrawals.approve')
        ->name('payouts.reject');

    Route::post('/payouts/{withdrawal}/clear-review', [PayoutQueueController::class, 'clearReview'])
        ->middleware('permission:withdrawals.approve')
        ->name('payouts.clear-review');

    // Automatic payouts through a payout provider (NOWPayments): send a
    // batch, confirm it with its 2FA code, ask again, or take a request
    // back to pay by hand.
    Route::post('/payouts/provider/send', [PayoutQueueController::class, 'sendToProvider'])
        ->middleware(['permission:withdrawals.approve', 'throttle:10,1'])
        ->name('payouts.provider.send');

    Route::post('/payouts/provider/confirm', [PayoutQueueController::class, 'confirmProviderBatch'])
        ->middleware(['permission:withdrawals.approve', 'throttle:10,1'])
        ->name('payouts.provider.confirm');

    Route::post('/payouts/{withdrawal}/provider/check', [PayoutQueueController::class, 'checkProvider'])
        ->middleware(['permission:withdrawals.approve', 'throttle:30,1'])
        ->name('payouts.provider.check');

    Route::post('/payouts/{withdrawal}/provider/manual', [PayoutQueueController::class, 'moveToManual'])
        ->middleware('permission:withdrawals.approve')
        ->name('payouts.provider.manual');

    // Deposit queue: deposits.review to see requests and open proof
    // screenshots, deposits.approve to act; DepositService re-checks it.
    Route::get('/deposits', [DepositQueueController::class, 'index'])
        ->middleware('permission:deposits.review')
        ->name('deposits.index');

    Route::get('/deposits/{deposit}/proof', [DepositQueueController::class, 'proof'])
        ->middleware('permission:deposits.review')
        ->name('deposits.proof');

    Route::post('/deposits/{deposit}/claim', [DepositQueueController::class, 'claim'])
        ->middleware('permission:deposits.approve')
        ->name('deposits.claim');

    Route::post('/deposits/{deposit}/approve', [DepositQueueController::class, 'approve'])
        ->middleware('permission:deposits.approve')
        ->name('deposits.approve');

    Route::post('/deposits/{deposit}/check', [DepositQueueController::class, 'check'])
        ->middleware(['permission:deposits.approve', 'throttle:30,1'])
        ->name('deposits.check');

    Route::post('/deposits/{deposit}/reject', [DepositQueueController::class, 'reject'])
        ->middleware('permission:deposits.approve')
        ->name('deposits.reject');

    // Card refunds and chargebacks: ask the provider again, or collect
    // money still owed from the advertiser's advertising balance.
    Route::post('/deposits/{deposit}/returns/check', [DepositQueueController::class, 'checkReturns'])
        ->middleware(['permission:deposits.approve', 'throttle:30,1'])
        ->name('deposits.returns.check');

    Route::post('/deposit-returns/{depositReturn}/collect', [DepositQueueController::class, 'collectReturn'])
        ->middleware(['permission:deposits.approve', 'throttle:30,1'])
        ->name('deposits.returns.collect');

    // Support queue: support.view to read tickets and their screenshots,
    // support.respond to assign, reply, add notes and close;
    // SupportService re-checks it.
    Route::get('/support', [SupportQueueController::class, 'index'])
        ->middleware('permission:support.view')
        ->name('support.index');

    Route::get('/support/{ticket}', [SupportQueueController::class, 'show'])
        ->middleware('permission:support.view')
        ->name('support.show');

    Route::get('/support/{ticket}/messages/{message}/attachment', [SupportQueueController::class, 'attachment'])
        ->middleware('permission:support.view')
        ->name('support.attachment');

    Route::post('/support/{ticket}/assign', [SupportQueueController::class, 'assign'])
        ->middleware('permission:support.respond')
        ->name('support.assign');

    Route::post('/support/{ticket}/reply', [SupportQueueController::class, 'reply'])
        ->middleware(['permission:support.respond', 'throttle:60,1'])
        ->name('support.reply');

    Route::post('/support/{ticket}/note', [SupportQueueController::class, 'note'])
        ->middleware(['permission:support.respond', 'throttle:60,1'])
        ->name('support.note');

    Route::post('/support/{ticket}/close', [SupportQueueController::class, 'close'])
        ->middleware('permission:support.respond')
        ->name('support.close');

    // User management: users.view to search and open accounts. Status
    // changes need users.status.manage (re-checked by
    // AccountStatusTransitioner); balance adjustments need ledger.adjust
    // (re-checked by AdministrativeAdjustmentService, which posts through
    // the double-entry ledger and writes its own audit event).
    Route::get('/users', [UserManagementController::class, 'index'])
        ->middleware('permission:users.view')
        ->name('users.index');

    Route::get('/users/{user}', [UserManagementController::class, 'show'])
        ->middleware('permission:users.view')
        ->name('users.show');

    Route::post('/users/{user}/status', [UserManagementController::class, 'updateStatus'])
        ->middleware(['permission:users.status.manage', 'throttle:30,1'])
        ->name('users.status');

    Route::post('/users/{user}/adjust-balance', [UserManagementController::class, 'adjustBalance'])
        ->middleware(['permission:ledger.adjust', 'throttle:30,1'])
        ->name('users.adjust-balance');

    // Referrals: read-only, users.view.
    Route::get('/referrals', [ReferralAdminController::class, 'index'])
        ->middleware('permission:users.view')
        ->name('referrals.index');

    // Platform settings: settings.manage for the page and for country
    // setting changes, each written with an audit event.
    Route::get('/settings', [PlatformSettingsController::class, 'show'])
        ->middleware('permission:settings.manage')
        ->name('settings.show');

    Route::put('/settings/countries/{country}', [PlatformSettingsController::class, 'updateCountry'])
        ->middleware(['permission:settings.manage', 'throttle:60,1'])
        ->name('settings.countries.update');

    // Fraud flags: risk.review to see and review them, re-checked by
    // RiskFlagService, which writes an audit event for every review.
    Route::get('/risk', [RiskReviewController::class, 'index'])
        ->middleware('permission:risk.review')
        ->name('risk.index');

    Route::get('/risk/users/{user}', [RiskReviewController::class, 'show'])
        ->middleware('permission:risk.review')
        ->name('risk.show');

    Route::post('/risk/flags/{riskFlag}/clear', [RiskReviewController::class, 'clear'])
        ->middleware(['permission:risk.review', 'throttle:60,1'])
        ->name('risk.flags.clear');

    Route::post('/risk/flags/{riskFlag}/confirm', [RiskReviewController::class, 'confirm'])
        ->middleware(['permission:risk.review', 'throttle:60,1'])
        ->name('risk.flags.confirm');

    // Audit log: read-only, audit.view.
    Route::get('/audit', [AuditLogController::class, 'index'])
        ->middleware('permission:audit.view')
        ->name('audit.index');

    Route::post('/staff-access', [StaffAccessController::class, 'store'])
        ->middleware(['permission:staff.manage', 'throttle:staff-role-changes'])
        ->name('staff-access.store');
});
