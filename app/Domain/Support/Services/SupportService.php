<?php

declare(strict_types=1);

namespace App\Domain\Support\Services;

use App\Domain\Notification\Services\Notifier;
use App\Domain\Support\Enums\MessageKind;
use App\Domain\Support\Enums\SupportErrorCode;
use App\Domain\Support\Enums\TicketCategory;
use App\Domain\Support\Enums\TicketStatus;
use App\Domain\Support\Exceptions\SupportException;
use App\Domain\Support\Models\SupportMessage;
use App\Domain\Support\Models\SupportTicket;
use App\Models\User;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The only path by which support tickets and their messages are written.
 *
 * A user opens a ticket (optionally linked to one of their own
 * submissions, withdrawals, deposits or campaigns), replies, and can mark
 * it solved. Staff with support.respond assign it to themselves, reply,
 * add internal notes the user never sees, and close it.
 *
 *   open      waiting for staff    <- new ticket, or the user replied
 *   answered  waiting for the user <- staff replied
 *   closed    done                 <- user marked solved, or staff closed
 *
 * Each step is one database transaction that locks the ticket row (or,
 * when opening, the user's row, so the open-ticket limits are counted
 * under a lock). Notices go out after the transaction commits.
 */
final class SupportService
{
    public const string PERMISSION_VIEW = 'support.view';

    public const string PERMISSION_RESPOND = 'support.respond';

    private const array ATTACHMENT_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private readonly SupportLinkedItems $linkedItems,
        private readonly Notifier $notifier,
    ) {}

    // ---------------------------------------------------------------
    // User actions
    // ---------------------------------------------------------------

    public function open(
        User $user,
        string $category,
        string $subject,
        string $body,
        ?string $linkedId = null,
        ?UploadedFile $attachment = null,
    ): SupportTicket {
        $this->assertUserCanUseSupport($user);

        $category = TicketCategory::tryFrom($category);

        if ($category === null) {
            throw SupportException::because(SupportErrorCode::InvalidCategory);
        }

        $subject = self::cleanSubject($subject);
        $body = self::cleanBody($body);

        $linkedId = $linkedId === null ? '' : trim($linkedId);
        $linkType = null;

        if ($linkedId !== '') {
            $linkType = $category->linkType();

            if ($linkType === null || $this->linkedItems->findOwned($user, $linkType, $linkedId) === null) {
                throw SupportException::because(SupportErrorCode::UnknownItem);
            }
        }

        if ($attachment !== null) {
            $this->assertValidAttachment($attachment);
        }

        return $this->withStoredAttachment($attachment, 'support-attachments/'.$user->id, function (?string $path) use ($user, $category, $subject, $body, $linkType, $linkedId): SupportTicket {
            return DB::transaction(function () use ($user, $category, $subject, $body, $linkType, $linkedId, $path): SupportTicket {
                // Serialises ticket creation for this user: the limits
                // below are counted only after this lock is held.
                User::query()->whereKey($user->id)->lockForUpdate()->first();

                if ($this->activeCountFor($user) >= max(1, (int) config('support.max_open_per_user', 5))) {
                    throw SupportException::because(SupportErrorCode::TooManyOpen);
                }

                $today = SupportTicket::query()
                    ->where('user_id', $user->id)
                    ->where('created_at', '>', Carbon::now()->subDay())
                    ->count();

                if ($today >= max(1, (int) config('support.max_new_per_day', 10))) {
                    throw SupportException::because(SupportErrorCode::TooManyToday);
                }

                $now = Carbon::now();

                $ticket = new SupportTicket;
                $ticket->user_id = $user->id;
                $ticket->category = $category;
                $ticket->subject = $subject;
                $ticket->status = TicketStatus::Open;
                $ticket->linked_type = $linkType;
                $ticket->linked_id = $linkType !== null ? $linkedId : null;
                $ticket->last_user_message_at = $now;
                $ticket->save();

                $this->addMessage($ticket, $user, MessageKind::User, $body, $path);

                $this->notifier->supportTicketOpened($ticket);

                return $ticket;
            });
        });
    }

    /**
     * The owner's reply. Replying to a ticket closed in the last
     * support.reopen_days days opens it again.
     */
    public function reply(User $user, SupportTicket $ticket, string $body, ?UploadedFile $attachment = null): SupportMessage
    {
        $this->assertUserCanUseSupport($user);

        $body = self::cleanBody($body);

        if ($attachment !== null) {
            $this->assertValidAttachment($attachment);
        }

        return $this->withStoredAttachment($attachment, 'support-attachments/'.$user->id, function (?string $path) use ($user, $ticket, $body): SupportMessage {
            return $this->inLockedTransaction($ticket, function (SupportTicket $locked) use ($user, $body, $path): SupportMessage {
                if ($locked->user_id !== $user->id) {
                    throw SupportException::because(SupportErrorCode::NotPermitted);
                }

                if ($locked->status === TicketStatus::Closed && ! $this->canReopen($locked)) {
                    throw SupportException::because(SupportErrorCode::Closed);
                }

                $locked->status = TicketStatus::Open;
                $locked->closed_at = null;
                $locked->closed_by = null;
                $locked->last_user_message_at = Carbon::now();
                $locked->save();

                $message = $this->addMessage($locked, $user, MessageKind::User, $body, $path);

                $this->notifier->supportUserReplied($locked);

                return $message;
            });
        });
    }

    /** The owner marks their ticket solved. */
    public function closeByUser(User $user, SupportTicket $ticket): SupportTicket
    {
        return $this->inLockedTransaction($ticket, function (SupportTicket $locked) use ($user): SupportTicket {
            if ($locked->user_id !== $user->id) {
                throw SupportException::because(SupportErrorCode::NotPermitted);
            }

            if ($locked->status === TicketStatus::Closed) {
                throw SupportException::because(SupportErrorCode::InvalidState);
            }

            $locked->status = TicketStatus::Closed;
            $locked->closed_at = Carbon::now();
            $locked->closed_by = $user->id;
            $locked->save();

            return $locked;
        });
    }

    // ---------------------------------------------------------------
    // Staff actions
    // ---------------------------------------------------------------

    /**
     * Assigns the ticket to this staff member so others know who is on
     * it. Support moves no money, so anyone with support.respond can take
     * a ticket over from someone else; the page shows who has it.
     */
    public function assignToSelf(User $staff, SupportTicket $ticket): SupportTicket
    {
        $this->assertStaffCanRespond($staff);

        return $this->inLockedTransaction($ticket, function (SupportTicket $locked) use ($staff): SupportTicket {
            $this->assertNotOwnTicket($staff, $locked);

            if ($locked->status === TicketStatus::Closed) {
                throw SupportException::because(SupportErrorCode::InvalidState);
            }

            if ($locked->assigned_to !== $staff->id) {
                $locked->assigned_to = $staff->id;
                $locked->assigned_at = Carbon::now();
                $locked->save();
            }

            return $locked;
        });
    }

    /**
     * A reply the user reads. Assigns an unassigned ticket to the staff
     * member who replied, and opens a closed one again (as waiting for
     * the user).
     */
    public function staffReply(User $staff, SupportTicket $ticket, string $body, ?UploadedFile $attachment = null): SupportMessage
    {
        $this->assertStaffCanRespond($staff);

        $body = self::cleanBody($body);

        if ($attachment !== null) {
            $this->assertValidAttachment($attachment);
        }

        return $this->withStoredAttachment($attachment, 'support-attachments/staff', function (?string $path) use ($staff, $ticket, $body): SupportMessage {
            return $this->inLockedTransaction($ticket, function (SupportTicket $locked) use ($staff, $body, $path): SupportMessage {
                $this->assertNotOwnTicket($staff, $locked);

                $now = Carbon::now();

                if ($locked->assigned_to === null) {
                    $locked->assigned_to = $staff->id;
                    $locked->assigned_at = $now;
                }

                $locked->status = TicketStatus::Answered;
                $locked->closed_at = null;
                $locked->closed_by = null;
                $locked->last_staff_message_at = $now;
                $locked->save();

                $message = $this->addMessage($locked, $staff, MessageKind::Staff, $body, $path);

                $this->notifier->supportReplied($locked);

                return $message;
            });
        });
    }

    /** An internal note for other staff. Never shown to the user and changes nothing else. */
    public function addNote(User $staff, SupportTicket $ticket, string $body): SupportMessage
    {
        $this->assertStaffCanRespond($staff);

        $body = self::cleanBody($body);

        return $this->inLockedTransaction($ticket, function (SupportTicket $locked) use ($staff, $body): SupportMessage {
            $this->assertNotOwnTicket($staff, $locked);

            return $this->addMessage($locked, $staff, MessageKind::Note, $body, null);
        });
    }

    public function closeByStaff(User $staff, SupportTicket $ticket): SupportTicket
    {
        $this->assertStaffCanRespond($staff);

        return $this->inLockedTransaction($ticket, function (SupportTicket $locked) use ($staff): SupportTicket {
            $this->assertNotOwnTicket($staff, $locked);

            if ($locked->status === TicketStatus::Closed) {
                throw SupportException::because(SupportErrorCode::InvalidState);
            }

            $locked->status = TicketStatus::Closed;
            $locked->closed_at = Carbon::now();
            $locked->closed_by = $staff->id;
            $locked->save();

            $this->notifier->supportClosed($locked);

            return $locked;
        });
    }

    // ---------------------------------------------------------------
    // Reads
    // ---------------------------------------------------------------

    public function activeCountFor(User $user): int
    {
        return SupportTicket::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [TicketStatus::Open->value, TicketStatus::Answered->value])
            ->count();
    }

    public function canReopen(SupportTicket $ticket): bool
    {
        if ($ticket->status !== TicketStatus::Closed) {
            return true;
        }

        $days = max(0, (int) config('support.reopen_days', 7));

        return $ticket->closed_at !== null && $ticket->closed_at->gt(Carbon::now()->subDays($days));
    }

    /**
     * Null when the user can open a new ticket right now, otherwise why not.
     */
    public function newTicketProblem(User $user): ?SupportErrorCode
    {
        if ($this->activeCountFor($user) >= max(1, (int) config('support.max_open_per_user', 5))) {
            return SupportErrorCode::TooManyOpen;
        }

        $today = SupportTicket::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>', Carbon::now()->subDay())
            ->count();

        if ($today >= max(1, (int) config('support.max_new_per_day', 10))) {
            return SupportErrorCode::TooManyToday;
        }

        return null;
    }

    public function attachmentDisk(): string
    {
        return (string) config('support.attachments.disk', 'local');
    }

    public static function maxMessageLength(): int
    {
        return max(1, (int) config('support.max_message_length', 5000));
    }

    // ---------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------

    private function addMessage(SupportTicket $ticket, User $author, MessageKind $kind, string $body, ?string $path): SupportMessage
    {
        $message = new SupportMessage;
        $message->ticket_id = $ticket->id;
        $message->author_id = $author->id;
        $message->kind = $kind;
        $message->body = $body;
        $message->attachment_path = $path;
        $message->save();

        // Keeps updated_at as "last activity" for every kind of message.
        $ticket->touch();

        return $message;
    }

    private static function cleanSubject(string $subject): string
    {
        $subject = trim($subject);

        if ($subject === '' || mb_strlen($subject) > 120 || preg_match('/[\x00-\x1F\x7F]/', $subject) === 1) {
            throw SupportException::because(SupportErrorCode::InvalidSubject);
        }

        return $subject;
    }

    /**
     * Keeps line breaks and tabs; refuses other control characters.
     */
    private static function cleanBody(string $body): string
    {
        $body = trim(str_replace(["\r\n", "\r"], "\n", $body));

        if ($body === ''
            || mb_strlen($body) > self::maxMessageLength()
            || preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $body) === 1
            || ! mb_check_encoding($body, 'UTF-8')
        ) {
            throw SupportException::because(SupportErrorCode::InvalidMessage);
        }

        return $body;
    }

    private function assertValidAttachment(UploadedFile $attachment): void
    {
        $maxBytes = max(1, (int) config('support.attachments.max_kilobytes', 5120)) * 1024;

        if (! $attachment->isValid() || $attachment->getSize() === false || $attachment->getSize() > $maxBytes) {
            throw SupportException::because(SupportErrorCode::InvalidAttachment);
        }

        // Sniff the file's own bytes, never the name or the browser's
        // claim, so a renamed script or SVG is refused.
        $path = $attachment->getRealPath();
        $sniffed = is_string($path) && $path !== '' ? (new finfo(FILEINFO_MIME_TYPE))->file($path) : false;

        if (! in_array($sniffed, self::ATTACHMENT_MIME_TYPES, true)) {
            throw SupportException::because(SupportErrorCode::InvalidAttachment);
        }
    }

    /**
     * Stores the attachment (if any) on the private disk, runs $callback
     * with its path, and deletes the file again if $callback fails.
     *
     * @template T
     *
     * @param  callable(?string): T  $callback
     * @return T
     */
    private function withStoredAttachment(?UploadedFile $attachment, string $directory, callable $callback): mixed
    {
        $path = null;

        if ($attachment !== null) {
            $stored = $attachment->store($directory, ['disk' => $this->attachmentDisk()]);

            if (! is_string($stored) || $stored === '') {
                throw SupportException::because(SupportErrorCode::InvalidAttachment);
            }

            $path = $stored;
        }

        try {
            return $callback($path);
        } catch (Throwable $exception) {
            if ($path !== null) {
                Storage::disk($this->attachmentDisk())->delete($path);
            }

            throw $exception;
        }
    }

    private function assertUserCanUseSupport(User $user): void
    {
        if (! $user->exists || $user->account_status->blocksProtectedRoutes()) {
            throw SupportException::because(SupportErrorCode::NotPermitted);
        }
    }

    private function assertStaffCanRespond(User $staff): void
    {
        if (! $staff->exists || ! $staff->can(self::PERMISSION_RESPOND) || $staff->account_status->blocksProtectedRoutes()) {
            throw SupportException::because(SupportErrorCode::NotPermitted);
        }
    }

    private function assertNotOwnTicket(User $staff, SupportTicket $ticket): void
    {
        if ($ticket->user_id === $staff->id) {
            throw SupportException::because(SupportErrorCode::OwnTicket);
        }
    }

    /**
     * @template T
     *
     * @param  callable(SupportTicket): T  $callback
     * @return T
     */
    private function inLockedTransaction(SupportTicket $ticket, callable $callback): mixed
    {
        return DB::transaction(function () use ($ticket, $callback) {
            $locked = SupportTicket::query()->whereKey($ticket->getKey())->lockForUpdate()->firstOrFail();

            return $callback($locked);
        });
    }
}
