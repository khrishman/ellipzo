<?php

declare(strict_types=1);

namespace App\Domain\Support\Services;

use App\Domain\Support\Enums\MessageKind;
use App\Domain\Support\Enums\TicketCategory;
use App\Domain\Support\Enums\TicketLinkType;
use App\Domain\Support\Enums\TicketStatus;
use App\Domain\Support\Models\SupportMessage;
use App\Domain\Support\Models\SupportTicket;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Shapes support data for the user's Support pages and the staff queue.
 * Only allowlisted fields leave here - never raw models or stored file
 * paths - and the user's pages never include internal notes or staff
 * names.
 */
final class SupportPresenter
{
    public function __construct(
        private readonly SupportService $support,
        private readonly SupportLinkedItems $linkedItems,
    ) {}

    // ---------------------------------------------------------------
    // User pages
    // ---------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    public function presentIndex(User $user): array
    {
        $tickets = SupportTicket::query()
            ->where('user_id', $user->id)
            ->orderByRaw("case when status = 'closed' then 1 else 0 end")
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $problem = $this->support->newTicketProblem($user);

        return [
            'tickets' => $tickets->map(fn (SupportTicket $t): array => $this->userSummary($t))->all(),
            'canOpen' => $problem === null,
            'blockedReason' => $problem?->message(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function presentCreate(User $user, ?string $category, ?string $item): array
    {
        $problem = $this->support->newTicketProblem($user);
        $choices = $this->linkedItems->choicesFor($user);

        // A link from another page can preselect a category and one of the
        // user's own items; anything else is quietly ignored.
        $selectedCategory = TicketCategory::tryFrom((string) $category);
        $selectedItem = null;
        $linkType = $selectedCategory?->linkType();

        if ($linkType !== null && is_string($item) && $item !== '' && $this->linkedItems->findOwned($user, $linkType, $item) !== null) {
            $selectedItem = $item;
        }

        return [
            'categories' => array_map(fn (TicketCategory $c): array => [
                'value' => $c->value,
                'label' => $c->label(),
                'linkType' => $c->linkType()?->value,
            ], TicketCategory::cases()),
            'linkChoices' => $choices,
            'selectedCategory' => $selectedCategory?->value,
            'selectedItem' => $selectedItem,
            'canOpen' => $problem === null,
            'blockedReason' => $problem?->message(),
            'maxMessageLength' => SupportService::maxMessageLength(),
            'maxAttachmentKilobytes' => self::maxAttachmentKilobytes(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function presentForOwner(SupportTicket $ticket): array
    {
        $messages = $ticket->messages()
            ->whereIn('kind', [MessageKind::User->value, MessageKind::Staff->value])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $reopenUntil = null;

        if ($ticket->status === TicketStatus::Closed && $ticket->closed_at !== null) {
            $until = $ticket->closed_at->copy()->addDays(max(0, (int) config('support.reopen_days', 7)));
            $reopenUntil = $until->isFuture() ? $until->toIso8601String() : null;
        }

        return [
            'ticket' => [
                ...$this->userSummary($ticket),
                'linked' => $this->linkedFor($ticket, null),
                'closedAt' => $ticket->closed_at?->toIso8601String(),
                'canReply' => $this->support->canReopen($ticket),
                'canClose' => $ticket->status !== TicketStatus::Closed,
                'reopenUntil' => $reopenUntil,
            ],
            'messages' => $messages->map(fn (SupportMessage $m): array => [
                'id' => $m->id,
                'fromStaff' => $m->kind === MessageKind::Staff,
                'author' => $m->kind === MessageKind::Staff ? 'Ellipzo support' : 'You',
                'body' => $m->body,
                'createdAt' => $m->created_at?->toIso8601String(),
                'attachmentUrl' => $m->attachment_path !== null ? route('support.attachment', [$ticket, $m]) : null,
            ])->all(),
            'maxMessageLength' => SupportService::maxMessageLength(),
            'maxAttachmentKilobytes' => self::maxAttachmentKilobytes(),
        ];
    }

    // ---------------------------------------------------------------
    // Staff pages
    // ---------------------------------------------------------------

    /**
     * @param  Collection<int, SupportTicket>  $tickets
     * @return list<array<string, mixed>>
     */
    public function presentQueue(Collection $tickets, User $viewer): array
    {
        return $tickets->map(fn (SupportTicket $t): array => $this->staffSummary($t, $viewer))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function presentForStaff(SupportTicket $ticket, User $viewer): array
    {
        $ticket->loadMissing(['user:id,name,email,created_at', 'assignee:id,name', 'closer:id,name']);

        $messages = $ticket->messages()
            ->with('author:id,name')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $otherTickets = SupportTicket::query()
            ->where('user_id', $ticket->user_id)
            ->whereKeyNot($ticket->getKey())
            ->count();

        return [
            'ticket' => [
                ...$this->staffSummary($ticket, $viewer),
                'linked' => $this->linkedFor($ticket, $viewer),
                'closedAt' => $ticket->closed_at?->toIso8601String(),
                'closedBy' => $ticket->closed_by === null ? null
                    : ($ticket->closed_by === $ticket->user_id ? 'the user' : $ticket->closer?->name),
                'userSince' => $ticket->user?->created_at?->toIso8601String(),
                'otherTickets' => $otherTickets,
            ],
            'messages' => $messages->map(fn (SupportMessage $m): array => [
                'id' => $m->id,
                'kind' => $m->kind->value,
                'author' => $m->author?->name,
                'body' => $m->body,
                'createdAt' => $m->created_at?->toIso8601String(),
                'attachmentUrl' => $m->attachment_path !== null ? route('admin.support.attachment', [$ticket, $m]) : null,
            ])->all(),
            'canRespond' => $viewer->can(SupportService::PERMISSION_RESPOND),
            'maxMessageLength' => SupportService::maxMessageLength(),
            'maxAttachmentKilobytes' => self::maxAttachmentKilobytes(),
        ];
    }

    // ---------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function userSummary(SupportTicket $t): array
    {
        return [
            'id' => $t->id,
            'reference' => $t->reference(),
            'subject' => $t->subject,
            'category' => $t->category->value,
            'categoryLabel' => $t->category->label(),
            'status' => $t->status->value,
            'statusLabel' => $t->status->label(),
            'createdAt' => $t->created_at?->toIso8601String(),
            'updatedAt' => $t->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function staffSummary(SupportTicket $t, User $viewer): array
    {
        return [
            'id' => $t->id,
            'reference' => $t->reference(),
            'subject' => $t->subject,
            'category' => $t->category->value,
            'categoryLabel' => $t->category->label(),
            'status' => $t->status->value,
            'statusLabel' => $t->status->staffLabel(),
            'user' => [
                'id' => $t->user?->id,
                'name' => $t->user?->name,
                'email' => $t->user?->email,
            ],
            'assignedTo' => $t->assignee?->name,
            'assignedToViewer' => $t->assigned_to === $viewer->id,
            'isViewersOwn' => $t->user_id === $viewer->id,
            'createdAt' => $t->created_at?->toIso8601String(),
            'updatedAt' => $t->updated_at?->toIso8601String(),
            'lastUserMessageAt' => $t->last_user_message_at?->toIso8601String(),
            'waitingSince' => $t->status === TicketStatus::Open ? $t->last_user_message_at?->toIso8601String() : null,
            'waitingHours' => $t->status === TicketStatus::Open && $t->last_user_message_at !== null
                ? (int) $t->last_user_message_at->diffInHours(Carbon::now())
                : null,
        ];
    }

    /**
     * @return array{type: string, label: string, url: string|null}|null
     */
    private function linkedFor(SupportTicket $ticket, ?User $staff): ?array
    {
        if ($ticket->linked_type === null || $ticket->linked_id === null) {
            return null;
        }

        /** @var TicketLinkType $type */
        $type = $ticket->linked_type;
        $label = $this->linkedItems->describeLinked($type, $ticket->linked_id);

        return [
            'type' => $type->value,
            'label' => $label ?? 'This item is no longer available.',
            'url' => $label === null ? null
                : ($staff === null ? SupportLinkedItems::userUrl($type, $ticket->linked_id) : $this->linkedItems->staffUrl($type, $ticket->linked_id, $staff)),
        ];
    }

    private static function maxAttachmentKilobytes(): int
    {
        return max(1, (int) config('support.attachments.max_kilobytes', 5120));
    }
}
