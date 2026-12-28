<?php

use App\Domain\Notification\Enums\NotificationType;
use App\Domain\Support\Enums\MessageKind;
use App\Domain\Support\Enums\SupportErrorCode;
use App\Domain\Support\Enums\TicketLinkType;
use App\Domain\Support\Enums\TicketStatus;
use App\Domain\Support\Exceptions\SupportException;
use App\Domain\Support\Models\SupportMessage;
use App\Domain\Support\Models\SupportTicket;
use App\Enums\AccountStatus;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Storage::fake('local');
    config(['campaigns.platform_fee_percent' => '0']);
});

function supportRefusal(callable $action): SupportErrorCode
{
    try {
        $action();
    } catch (SupportException $exception) {
        return $exception->reason;
    }

    throw new RuntimeException('Expected a SupportException.');
}

function supportNotices(User $user, NotificationType $type): int
{
    return $user->notifications()->where('type', $type->value)->count();
}

// ---------------------------------------------------------------
// Opening a ticket
// ---------------------------------------------------------------

test('a user opens a ticket with their first message, and support staff hear about it', function () {
    $staff = $this->supportStaff();
    $finance = $this->supportStaff('finance-operator');
    $user = $this->supportUser();

    $ticket = $this->support()->open($user, 'account', '  Cannot change my email  ', "Line one\r\nLine two");

    expect($ticket->status)->toBe(TicketStatus::Open)
        ->and($ticket->subject)->toBe('Cannot change my email')
        ->and($ticket->linked_type)->toBeNull()
        ->and($ticket->last_user_message_at)->not->toBeNull()
        ->and($ticket->reference())->toHaveLength(8);

    $message = $ticket->messages()->sole();
    expect($message->kind)->toBe(MessageKind::User)
        ->and($message->author_id)->toBe($user->id)
        ->and($message->body)->toBe("Line one\nLine two");

    expect(supportNotices($staff, NotificationType::StaffSupportWaiting))->toBe(1)
        ->and(supportNotices($finance, NotificationType::StaffSupportWaiting))->toBe(0)
        ->and(supportNotices($user, NotificationType::StaffSupportWaiting))->toBe(0);

    $notice = $staff->notifications()->first();
    expect($notice->data['url'])->toBe("/admin/support/{$ticket->id}")
        ->and($notice->data['ticket_id'])->toBe($ticket->id);
});

test('a ticket can be linked to the user’s own deposit, withdrawal, submission or campaign', function () {
    $depositor = $this->depositor();
    $deposit = $this->deposits()->request($depositor, 'esewa', '1000', 'ABC12345');

    $ticket = $this->support()->open($depositor, 'deposit', 'Deposit not added', 'I paid yesterday.', $deposit->id);

    expect($ticket->linked_type)->toBe(TicketLinkType::Deposit)
        ->and($ticket->linked_id)->toBe($deposit->id);

    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $worker = $this->eligibleUser();
    $submission = $this->submissionService()->submit($worker, $campaign, 'proof', null);

    expect($this->support()->open($worker, 'task', 'Task question', 'Why?', $submission->id)->linked_type)->toBe(TicketLinkType::Submission)
        ->and($this->support()->open($advertiser, 'campaign', 'Campaign question', 'How?', $campaign->id)->linked_type)->toBe(TicketLinkType::Campaign);
});

test('a ticket can never be linked to someone else’s item, or to an item of the wrong kind', function () {
    $owner = $this->depositor();
    $deposit = $this->deposits()->request($owner, 'esewa', '1000', 'ABC12345');
    $other = $this->depositor();

    expect(supportRefusal(fn () => $this->support()->open($other, 'deposit', 'Hi', 'Hi', $deposit->id)))->toBe(SupportErrorCode::UnknownItem)
        ->and(supportRefusal(fn () => $this->support()->open($owner, 'withdrawal', 'Hi', 'Hi', $deposit->id)))->toBe(SupportErrorCode::UnknownItem)
        ->and(supportRefusal(fn () => $this->support()->open($owner, 'account', 'Hi', 'Hi', $deposit->id)))->toBe(SupportErrorCode::UnknownItem)
        ->and(supportRefusal(fn () => $this->support()->open($owner, 'deposit', 'Hi', 'Hi', "' or 1=1 --")))->toBe(SupportErrorCode::UnknownItem);

    expect(SupportTicket::query()->count())->toBe(0);
});

test('subject, message and category are checked', function () {
    $user = $this->supportUser();

    expect(supportRefusal(fn () => $this->support()->open($user, 'nonsense', 'Hi', 'Hi')))->toBe(SupportErrorCode::InvalidCategory)
        ->and(supportRefusal(fn () => $this->support()->open($user, 'other', '   ', 'Hi')))->toBe(SupportErrorCode::InvalidSubject)
        ->and(supportRefusal(fn () => $this->support()->open($user, 'other', str_repeat('a', 121), 'Hi')))->toBe(SupportErrorCode::InvalidSubject)
        ->and(supportRefusal(fn () => $this->support()->open($user, 'other', "Bad\x07subject", 'Hi')))->toBe(SupportErrorCode::InvalidSubject)
        ->and(supportRefusal(fn () => $this->support()->open($user, 'other', 'Hi', '  ')))->toBe(SupportErrorCode::InvalidMessage)
        ->and(supportRefusal(fn () => $this->support()->open($user, 'other', 'Hi', str_repeat('a', 5001))))->toBe(SupportErrorCode::InvalidMessage)
        ->and(supportRefusal(fn () => $this->support()->open($user, 'other', 'Hi', "Null\x00byte")))->toBe(SupportErrorCode::InvalidMessage);

    // Tabs and line breaks are fine; so is non-English text.
    expect($this->support()->open($user, 'other', 'नमस्ते', "Col1\tCol2\nनमस्ते")->messages()->sole()->body)->toBe("Col1\tCol2\nनमस्ते");
});

test('a user can only have so many open tickets, and open so many a day', function () {
    $user = $this->supportUser();
    config(['support.max_open_per_user' => 2, 'support.max_new_per_day' => 3]);

    $first = $this->openTicket($user);
    $this->openTicket($user);

    expect(supportRefusal(fn () => $this->openTicket($user)))->toBe(SupportErrorCode::TooManyOpen)
        ->and($this->support()->newTicketProblem($user))->toBe(SupportErrorCode::TooManyOpen);

    $this->support()->closeByUser($user, $first);
    $this->openTicket($user);

    $this->support()->closeByUser($user, SupportTicket::query()->where('user_id', $user->id)->latest('id')->first());

    expect(supportRefusal(fn () => $this->openTicket($user)))->toBe(SupportErrorCode::TooManyToday);

    $this->travel(25)->hours();

    expect($this->openTicket($user)->status)->toBe(TicketStatus::Open);
});

test('suspended or closed accounts cannot use support', function () {
    $user = $this->supportUser();
    $user->forceFill(['account_status' => AccountStatus::Suspended])->save();

    expect(supportRefusal(fn () => $this->openTicket($user)))->toBe(SupportErrorCode::NotPermitted);
});

// ---------------------------------------------------------------
// Replies and closing
// ---------------------------------------------------------------

test('staff reply, the ticket waits for the user, and the user is told (by email by default)', function () {
    $staff = $this->supportStaff();
    $user = $this->supportUser();
    $ticket = $this->openTicket($user);

    $this->support()->staffReply($staff, $ticket, 'We are looking into it.');

    $ticket->refresh();
    expect($ticket->status)->toBe(TicketStatus::Answered)
        ->and($ticket->assigned_to)->toBe($staff->id)
        ->and($ticket->last_staff_message_at)->not->toBeNull();

    $notice = $user->notifications()->where('type', NotificationType::SupportReplied->value)->sole();
    expect($notice->data['url'])->toBe("/support/{$ticket->id}")
        ->and($notice->data['detail'])->toBeNull()
        ->and($notice->data['body'])->not->toContain('We are looking into it.')
        ->and(NotificationType::SupportReplied->emailByDefault())->toBeTrue();
});

test('the user’s reply goes back to staff: to the assignee only, once until they read it', function () {
    $assignee = $this->supportStaff();
    $otherStaff = $this->supportStaff();
    $user = $this->supportUser();
    $ticket = $this->openTicket($user);
    $otherStaff->notifications()->delete();
    $assignee->notifications()->delete();

    $this->support()->staffReply($assignee, $ticket, 'Can you send a screenshot?');
    $this->support()->reply($user, $ticket, 'Here it is.');
    $this->support()->reply($user, $ticket, 'And one more thing.');

    expect($ticket->fresh()->status)->toBe(TicketStatus::Open)
        ->and(supportNotices($assignee, NotificationType::StaffSupportWaiting))->toBe(1)
        ->and(supportNotices($otherStaff, NotificationType::StaffSupportWaiting))->toBe(0);

    $assignee->unreadNotifications->markAsRead();
    $this->support()->reply($user, $ticket, 'Any news?');

    expect(supportNotices($assignee, NotificationType::StaffSupportWaiting))->toBe(2);
});

test('an unassigned ticket’s reply goes to every support staff member', function () {
    $first = $this->supportStaff();
    $second = $this->supportStaff();
    $user = $this->supportUser();
    $ticket = $this->openTicket($user);
    $first->notifications()->delete();
    $second->notifications()->delete();

    $this->support()->reply($user, $ticket, 'Hello?');

    expect(supportNotices($first, NotificationType::StaffSupportWaiting))->toBe(1)
        ->and(supportNotices($second, NotificationType::StaffSupportWaiting))->toBe(1);
});

test('only the owner can reply to or close their ticket', function () {
    $user = $this->supportUser();
    $other = $this->supportUser();
    $ticket = $this->openTicket($user);

    expect(supportRefusal(fn () => $this->support()->reply($other, $ticket, 'Hi')))->toBe(SupportErrorCode::NotPermitted)
        ->and(supportRefusal(fn () => $this->support()->closeByUser($other, $ticket)))->toBe(SupportErrorCode::NotPermitted)
        ->and($ticket->messages()->count())->toBe(1);
});

test('a closed ticket can be reopened by the user for a while, then it stays closed', function () {
    $staff = $this->supportStaff();
    $user = $this->supportUser();
    $ticket = $this->openTicket($user);

    $this->support()->closeByStaff($staff, $ticket);
    expect($ticket->fresh()->status)->toBe(TicketStatus::Closed)
        ->and($ticket->fresh()->closed_by)->toBe($staff->id)
        ->and(supportNotices($user, NotificationType::SupportClosed))->toBe(1);

    $this->travel(6)->days();
    $this->support()->reply($user, $ticket, 'It happened again.');
    expect($ticket->fresh()->status)->toBe(TicketStatus::Open)
        ->and($ticket->fresh()->closed_at)->toBeNull();

    $this->support()->closeByUser($user, $ticket);
    expect($ticket->fresh()->closed_by)->toBe($user->id)
        ->and(supportRefusal(fn () => $this->support()->closeByUser($user, $ticket)))->toBe(SupportErrorCode::InvalidState);

    $this->travel(8)->days();
    expect(supportRefusal(fn () => $this->support()->reply($user, $ticket, 'Still broken')))->toBe(SupportErrorCode::Closed);
});

// ---------------------------------------------------------------
// Staff rules
// ---------------------------------------------------------------

test('notes are staff-only and change nothing else', function () {
    $staff = $this->supportStaff();
    $user = $this->supportUser();
    $ticket = $this->openTicket($user);

    $this->support()->addNote($staff, $ticket, 'Checked the wallet, nothing yet.');

    expect($ticket->fresh()->status)->toBe(TicketStatus::Open)
        ->and($ticket->fresh()->assigned_to)->toBeNull()
        ->and($ticket->messages()->where('kind', MessageKind::Note->value)->count())->toBe(1)
        ->and($user->notifications()->count())->toBe(0);
});

test('staff can assign a ticket to themselves and take it over', function () {
    $first = $this->supportStaff();
    $second = $this->supportStaff();
    $ticket = $this->openTicket($this->supportUser());

    $this->support()->assignToSelf($first, $ticket);
    expect($ticket->fresh()->assigned_to)->toBe($first->id);

    $this->support()->assignToSelf($second, $ticket);
    expect($ticket->fresh()->assigned_to)->toBe($second->id);

    $this->support()->closeByStaff($second, $ticket);
    expect(supportRefusal(fn () => $this->support()->assignToSelf($first, $ticket)))->toBe(SupportErrorCode::InvalidState);
});

test('staff cannot handle their own ticket, and need support.respond to act', function () {
    $staff = $this->supportStaff();
    $own = $this->openTicket($staff);

    expect(supportRefusal(fn () => $this->support()->staffReply($staff, $own, 'Hi')))->toBe(SupportErrorCode::OwnTicket)
        ->and(supportRefusal(fn () => $this->support()->addNote($staff, $own, 'Hi')))->toBe(SupportErrorCode::OwnTicket)
        ->and(supportRefusal(fn () => $this->support()->closeByStaff($staff, $own)))->toBe(SupportErrorCode::OwnTicket)
        ->and(supportRefusal(fn () => $this->support()->assignToSelf($staff, $own)))->toBe(SupportErrorCode::OwnTicket);

    $ticket = $this->openTicket($this->supportUser());
    $viewer = User::factory()->create();
    $viewer->givePermissionTo(Permission::findByName('support.view'));
    $finance = $this->supportStaff('finance-operator');

    expect(supportRefusal(fn () => $this->support()->staffReply($viewer, $ticket, 'Hi')))->toBe(SupportErrorCode::NotPermitted)
        ->and(supportRefusal(fn () => $this->support()->closeByStaff($finance, $ticket)))->toBe(SupportErrorCode::NotPermitted);

    $staff->forceFill(['account_status' => AccountStatus::Suspended])->save();
    expect(supportRefusal(fn () => $this->support()->staffReply($staff->fresh(), $ticket, 'Hi')))->toBe(SupportErrorCode::NotPermitted);
});

// ---------------------------------------------------------------
// Attachments and records
// ---------------------------------------------------------------

test('screenshots are sniffed, stored privately, and removed again when the action fails', function () {
    $user = $this->supportUser();

    $ticket = $this->support()->open($user, 'other', 'With picture', 'See attached', null, $this->supportPng());
    $path = $ticket->messages()->sole()->attachment_path;

    expect($path)->toStartWith("support-attachments/{$user->id}/");
    Storage::disk('local')->assertExists($path);

    $fake = UploadedFile::fake()->createWithContent('evil.png', '<svg onload="alert(1)"></svg>');
    expect(supportRefusal(fn () => $this->support()->reply($user, $ticket, 'Hi', $fake)))->toBe(SupportErrorCode::InvalidAttachment);

    // A failing open (too many open tickets) leaves no file behind.
    config(['support.max_open_per_user' => 1]);
    expect(supportRefusal(fn () => $this->support()->open($user, 'other', 'Again', 'Again', null, $this->supportPng('two.png'))))->toBe(SupportErrorCode::TooManyOpen);
    expect(Storage::disk('local')->allFiles("support-attachments/{$user->id}"))->toHaveCount(1);
});

test('messages are append-only and tickets cannot be deleted or re-pointed', function () {
    $user = $this->supportUser();
    $ticket = $this->openTicket($user);
    $message = $ticket->messages()->sole();

    expect(fn () => $message->forceFill(['body' => 'edited'])->save())->toThrow(LogicException::class)
        ->and(fn () => $message->delete())->toThrow(LogicException::class)
        ->and(fn () => $ticket->delete())->toThrow(LogicException::class)
        ->and(fn () => $ticket->forceFill(['user_id' => $this->supportUser()->id])->save())->toThrow(LogicException::class)
        ->and(SupportMessage::query()->sole()->body)->toBe('Something went wrong.');
});
