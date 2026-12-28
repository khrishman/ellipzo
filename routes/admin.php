<?php

use App\Http\Controllers\Admin\AdminLedgerController;
use App\Http\Controllers\Admin\AdminOverviewController;
use App\Http\Controllers\Admin\CampaignModerationController;
use App\Http\Controllers\Admin\DepositQueueController;
use App\Http\Controllers\Admin\PayoutQueueController;
use App\Http\Controllers\Admin\StaffAccessController;
use App\Http\Controllers\Admin\SubmissionModerationController;
use App\Http\Controllers\Admin\SupportQueueController;
use Illuminate\Support\Facades\Route;

// Every route below requires a verified, authenticated, non-restricted
// session plus its own specific permission - there is no shared "is
// staff" gate. A normal authenticated user reaches the permission
// middleware and gets a 403; they never reach a controller. A
// suspended/closed staff member is blocked by 'account.protected' before
// 'verified' or any permission check ever runs, regardless of what
// Spatie permissions they still hold.
Route::middleware(['auth', 'account.protected', 'verified'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [AdminOverviewController::class, 'show'])
        ->middleware('permission:admin.overview.view')
        ->name('overview');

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
    Route::post('/submissions/{submission}/approve', [SubmissionModerationController::class, 'approve'])
        ->middleware('permission:submissions.moderate')
        ->name('submissions.approve');
    Route::post('/submissions/{submission}/reject', [SubmissionModerationController::class, 'reject'])
        ->middleware('permission:submissions.moderate')
        ->name('submissions.reject');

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

    Route::post('/staff-access', [StaffAccessController::class, 'store'])
        ->middleware(['permission:staff.manage', 'throttle:staff-role-changes'])
        ->name('staff-access.store');
});
