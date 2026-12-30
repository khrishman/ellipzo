<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Admin\Services\AdminDashboardMetrics;
use App\Domain\Admin\Services\AuditLogPresenter;
use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The admin home page. Every number is real and read-only (see
 * AdminDashboardMetrics). Each block is limited to what the viewer can
 * already open elsewhere: queues by their own permission, money totals
 * by ledger.view, recent staff actions by audit.view - so a moderator or
 * support agent never sees finance figures here.
 */
class AdminOverviewController extends Controller
{
    public function __construct(
        private readonly AdminDashboardMetrics $metrics,
        private readonly AuditLogPresenter $audit,
    ) {}

    public function show(Request $request): Response
    {
        $viewer = $request->user();
        $canViewMoney = $viewer->can('ledger.view');
        $canViewAudit = $viewer->can('audit.view');

        return Inertia::render('admin/overview', [
            'users' => $this->metrics->users(),
            'queues' => $this->metrics->queues($viewer),
            'activity' => $this->metrics->activity(),
            'money' => $canViewMoney ? $this->metrics->money() : null,
            'recentAudit' => $canViewAudit
                ? $this->audit->present(AuditEvent::query()->with('actor:id,name,email')->orderByDesc('created_at')->orderByDesc('id')->limit(8)->get())
                : null,
            'canViewUsers' => $viewer->can('users.view'),
        ]);
    }
}
