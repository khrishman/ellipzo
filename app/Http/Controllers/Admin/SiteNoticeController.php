<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Admin\Models\SiteNotice;
use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Site-wide notices (settings.manage). A notice is a banner every signed-in
 * user sees while it is live; only the newest live one shows. Nothing is
 * emailed. Posting and ending a notice are both audited.
 */
final class SiteNoticeController extends Controller
{
    public function index(): Response
    {
        $notices = SiteNotice::query()->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get();

        return Inertia::render('admin/notices/index', [
            'notices' => $notices->map(fn (SiteNotice $n): array => [
                'id' => $n->id,
                'message' => $n->message,
                'tone' => $n->tone,
                'startsAt' => $n->starts_at->toIso8601String(),
                'endsAt' => $n->ends_at?->toIso8601String(),
                'isLive' => $n->isLive(),
                'isUpcoming' => $n->starts_at->isFuture(),
            ])->values()->all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'min:3', 'max:500'],
            'tone' => ['required', Rule::in(SiteNotice::TONES)],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:now'],
        ]);

        $startsAt = isset($validated['starts_at']) ? Carbon::parse($validated['starts_at'])->utc() : Carbon::now();
        $endsAt = isset($validated['ends_at']) ? Carbon::parse($validated['ends_at'])->utc() : null;

        if ($endsAt !== null && $endsAt->lte($startsAt)) {
            return back()->withErrors(['ends_at' => 'The end must be after the start.'])->withInput();
        }

        $notice = new SiteNotice;
        $notice->message = trim($validated['message']);
        $notice->tone = $validated['tone'];
        $notice->starts_at = $startsAt;
        $notice->ends_at = $endsAt;
        $notice->created_by = $request->user()->id;
        $notice->save();

        AuditEvent::record(
            actor: $request->user(),
            action: 'site_notice.posted',
            entityType: 'site_notice',
            entityId: $notice->id,
            before: [],
            after: ['message' => $notice->message, 'tone' => $notice->tone, 'starts_at' => $startsAt->toIso8601String(), 'ends_at' => $endsAt?->toIso8601String()],
            reason: 'Site notice posted.',
        );

        Cache::forget(SiteNotice::CACHE_KEY);

        return back()->with('status', 'notice-posted');
    }

    public function end(Request $request, SiteNotice $notice): RedirectResponse
    {
        $now = Carbon::now();

        if ($notice->ends_at !== null && $notice->ends_at->lte($now)) {
            return back();
        }

        $before = ['ends_at' => $notice->ends_at?->toIso8601String()];
        $notice->ends_at = $now;
        $notice->save();

        AuditEvent::record(
            actor: $request->user(),
            action: 'site_notice.ended',
            entityType: 'site_notice',
            entityId: $notice->id,
            before: $before,
            after: ['ends_at' => $now->toIso8601String()],
            reason: 'Site notice ended.',
        );

        Cache::forget(SiteNotice::CACHE_KEY);

        return back()->with('status', 'notice-ended');
    }
}
