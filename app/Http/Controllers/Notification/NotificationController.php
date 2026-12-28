<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notification;

use App\Domain\Notification\Services\NotificationPresenter;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The signed-in user's own notices. Every lookup goes through
 * $request->user()->notifications(), so another user's notice answers 404.
 */
final class NotificationController extends Controller
{
    public function __construct(private readonly NotificationPresenter $presenter) {}

    public function index(Request $request): Response
    {
        return Inertia::render('notifications/index', $this->presenter->presentList($request->user()));
    }

    /** Marks one notice read and goes to the page it is about. */
    public function open(Request $request, string $notification): RedirectResponse
    {
        $found = $request->user()->notifications()->whereKey($notification)->firstOrFail();
        $found->markAsRead();

        return redirect(NotificationPresenter::safeUrl($found->data['url'] ?? null));
    }

    public function markAllRead(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return back();
    }
}
