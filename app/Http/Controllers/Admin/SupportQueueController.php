<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Support\Enums\TicketStatus;
use App\Domain\Support\Exceptions\SupportException;
use App\Domain\Support\Models\SupportMessage;
use App\Domain\Support\Models\SupportTicket;
use App\Domain\Support\Services\SupportPresenter;
use App\Domain\Support\Services\SupportService;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Support\AttachmentResponse;
use App\Http\Requests\Support\SupportMessageRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The staff support queue. Viewing tickets and their screenshots needs
 * support.view; assigning, replying, notes and closing need
 * support.respond (routes/admin.php), and SupportService re-checks that
 * permission itself.
 */
final class SupportQueueController extends Controller
{
    private const array FILTERS = ['open', 'mine', 'answered', 'closed', 'all'];

    public function __construct(
        private readonly SupportService $support,
        private readonly SupportPresenter $presenter,
    ) {}

    public function index(Request $request): Response
    {
        $filter = $request->query('status');
        $filter = is_string($filter) && in_array($filter, self::FILTERS, true) ? $filter : 'open';
        $viewer = $request->user();

        $query = SupportTicket::query()->with(['user:id,name,email', 'assignee:id,name']);

        // Waiting tickets come oldest-waiting first, so nobody is left
        // behind; the rest show the latest activity first.
        $query = match ($filter) {
            'open' => $query->where('status', TicketStatus::Open->value)
                ->orderBy('last_user_message_at')->orderBy('id'),
            'mine' => $query->where('assigned_to', $viewer->id)
                ->whereIn('status', [TicketStatus::Open->value, TicketStatus::Answered->value])
                ->orderByRaw("case when status = 'open' then 0 else 1 end")
                ->orderBy('last_user_message_at')->orderBy('id'),
            'all' => $query->orderByDesc('updated_at')->orderByDesc('id'),
            default => $query->where('status', $filter)->orderByDesc('updated_at')->orderByDesc('id'),
        };

        return Inertia::render('admin/support/index', [
            'tickets' => $this->presenter->presentQueue($query->limit(100)->get(), $viewer),
            'filter' => $filter,
            'filters' => self::FILTERS,
            'openCount' => SupportTicket::query()->where('status', TicketStatus::Open->value)->count(),
            'canRespond' => $viewer->can(SupportService::PERMISSION_RESPOND),
        ]);
    }

    public function show(Request $request, SupportTicket $ticket): Response
    {
        return Inertia::render('admin/support/show', $this->presenter->presentForStaff($ticket, $request->user()));
    }

    public function assign(Request $request, SupportTicket $ticket): RedirectResponse
    {
        return $this->attempt(fn () => $this->support->assignToSelf($request->user(), $ticket), 'support-assigned');
    }

    public function reply(SupportMessageRequest $request, SupportTicket $ticket): RedirectResponse
    {
        return $this->attempt(fn () => $this->support->staffReply(
            $request->user(),
            $ticket,
            $request->string('message')->toString(),
            $request->file('attachment'),
        ), 'support-replied');
    }

    public function note(Request $request, SupportTicket $ticket): RedirectResponse
    {
        $request->validate([
            'note' => ['required', 'string', 'max:'.SupportService::maxMessageLength()],
        ]);

        return $this->attempt(fn () => $this->support->addNote(
            $request->user(),
            $ticket,
            $request->string('note')->toString(),
        ), 'support-noted');
    }

    public function close(Request $request, SupportTicket $ticket): RedirectResponse
    {
        return $this->attempt(fn () => $this->support->closeByStaff($request->user(), $ticket), 'support-closed');
    }

    public function attachment(SupportTicket $ticket, SupportMessage $message): StreamedResponse
    {
        return AttachmentResponse::for($ticket, $message, $this->support->attachmentDisk());
    }

    private function attempt(callable $action, string $status): RedirectResponse
    {
        try {
            $action();
        } catch (SupportException $exception) {
            return back()->withErrors(['support' => $exception->getMessage()])->withInput();
        }

        return back()->with('status', $status);
    }
}
