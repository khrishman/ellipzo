<?php

declare(strict_types=1);

namespace App\Http\Controllers\Support;

use App\Domain\Support\Enums\MessageKind;
use App\Domain\Support\Enums\SupportErrorCode;
use App\Domain\Support\Exceptions\SupportException;
use App\Domain\Support\Models\SupportMessage;
use App\Domain\Support\Models\SupportTicket;
use App\Domain\Support\Services\SupportPresenter;
use App\Domain\Support\Services\SupportService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Support\StoreSupportTicketRequest;
use App\Http\Requests\Support\SupportMessageRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The signed-in user's own support requests. Only ever acts on
 * $request->user(); a ticket id in the URL that belongs to someone else
 * is answered with 404, never 403, so ids can't be probed.
 */
final class SupportTicketController extends Controller
{
    public function __construct(
        private readonly SupportService $support,
        private readonly SupportPresenter $presenter,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('support/index', $this->presenter->presentIndex($request->user()));
    }

    public function create(Request $request): Response
    {
        $category = $request->query('category');
        $item = $request->query('item');

        return Inertia::render('support/create', $this->presenter->presentCreate(
            $request->user(),
            is_string($category) ? $category : null,
            is_string($item) ? $item : null,
        ));
    }

    public function store(StoreSupportTicketRequest $request): RedirectResponse
    {
        try {
            $ticket = $this->support->open(
                $request->user(),
                $request->string('category')->toString(),
                $request->string('subject')->toString(),
                $request->string('message')->toString(),
                $request->filled('item') ? $request->string('item')->toString() : null,
                $request->file('attachment'),
            );
        } catch (SupportException $exception) {
            return back()->withErrors([self::fieldFor($exception->reason) => $exception->getMessage()])->withInput();
        }

        return redirect()->route('support.show', $ticket)->with('status', 'support-opened');
    }

    public function show(Request $request, SupportTicket $ticket): Response
    {
        $this->assertOwner($request, $ticket);

        return Inertia::render('support/show', $this->presenter->presentForOwner($ticket));
    }

    public function reply(SupportMessageRequest $request, SupportTicket $ticket): RedirectResponse
    {
        $this->assertOwner($request, $ticket);

        try {
            $this->support->reply($request->user(), $ticket, $request->string('message')->toString(), $request->file('attachment'));
        } catch (SupportException $exception) {
            return back()->withErrors([self::fieldFor($exception->reason) => $exception->getMessage()])->withInput();
        }

        return redirect()->route('support.show', $ticket)->with('status', 'support-replied');
    }

    public function close(Request $request, SupportTicket $ticket): RedirectResponse
    {
        $this->assertOwner($request, $ticket);

        try {
            $this->support->closeByUser($request->user(), $ticket);
        } catch (SupportException $exception) {
            return back()->withErrors(['support' => $exception->getMessage()]);
        }

        return redirect()->route('support.show', $ticket)->with('status', 'support-closed');
    }

    public function attachment(Request $request, SupportTicket $ticket, SupportMessage $message): StreamedResponse
    {
        $this->assertOwner($request, $ticket);

        // Internal notes never carry files today, but the owner must never
        // reach one even if that changes.
        abort_if($message->kind === MessageKind::Note, 404);

        return AttachmentResponse::for($ticket, $message, $this->support->attachmentDisk());
    }

    private function assertOwner(Request $request, SupportTicket $ticket): void
    {
        abort_unless($ticket->user_id === $request->user()->id, 404);
    }

    private static function fieldFor(SupportErrorCode $reason): string
    {
        return match ($reason) {
            SupportErrorCode::InvalidCategory => 'category',
            SupportErrorCode::InvalidSubject => 'subject',
            SupportErrorCode::InvalidMessage => 'message',
            SupportErrorCode::UnknownItem => 'item',
            SupportErrorCode::InvalidAttachment => 'attachment',
            default => 'support',
        };
    }
}
