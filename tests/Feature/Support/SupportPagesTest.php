<?php

use App\Domain\Support\Enums\TicketStatus;
use App\Domain\Support\Models\SupportTicket;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
});

// ---------------------------------------------------------------
// Help page
// ---------------------------------------------------------------

test('the help page shows answers built from config, for guests and members', function () {
    config(['campaigns.hold_days' => 7, 'campaigns.new_account_hold_days' => 14, 'payouts.limits.minimum' => '1.00']);

    $this->get('/help')->assertOk()->assertInertia(fn ($page) => $page
        ->component('public/help')
        ->where('signedIn', false)
        ->where('facts.holdDays', 7)
        ->where('facts.newAccountHoldDays', 14)
        ->where('facts.payoutMinimumUsd', '1.00'));

    $this->actingAs($this->supportUser())->get('/help')->assertInertia(fn ($page) => $page->where('signedIn', true));
});

// ---------------------------------------------------------------
// User pages
// ---------------------------------------------------------------

test('guests are sent to log in', function () {
    $this->get('/support')->assertRedirect('/login');
    $this->get('/support/new')->assertRedirect('/login');
    $this->post('/support', [])->assertRedirect('/login');
});

test('the support page lists only the user’s own requests, open ones first', function () {
    $user = $this->supportUser();
    $closed = $this->openTicket($user, subject: 'Old problem');
    $this->support()->closeByUser($user, $closed);
    $this->travel(1)->minutes();
    $open = $this->openTicket($user, subject: 'New problem');
    $this->openTicket($this->supportUser(), subject: 'Someone else');

    $this->actingAs($user)->get('/support')->assertOk()->assertInertia(fn ($page) => $page
        ->component('support/index')
        ->where('canOpen', true)
        ->has('tickets', 2)
        ->where('tickets.0.id', $open->id)
        ->where('tickets.0.statusLabel', 'Waiting for our team')
        ->where('tickets.1.id', $closed->id)
        ->where('tickets.1.status', 'closed'));
});

test('the new request page offers only the user’s own items and can preselect one', function () {
    $user = $this->depositor();
    $mine = $this->deposits()->request($user, 'esewa', '1000', 'ABC12345');
    $theirs = $this->deposits()->request($this->depositor(), 'esewa', '2000', 'XYZ12345');

    $this->actingAs($user)->get("/support/new?category=deposit&item={$mine->id}")->assertOk()->assertInertia(fn ($page) => $page
        ->component('support/create')
        ->has('categories', 6)
        ->has('linkChoices.deposit', 1)
        ->where('linkChoices.deposit.0.id', $mine->id)
        ->where('linkChoices.deposit.0.label', fn (string $label) => str_contains($label, 'NPR 1000.00 by eSewa'))
        ->has('linkChoices.withdrawal', 0)
        ->where('selectedCategory', 'deposit')
        ->where('selectedItem', $mine->id));

    $this->actingAs($user)->get("/support/new?category=deposit&item={$theirs->id}")
        ->assertInertia(fn ($page) => $page->where('selectedItem', null));
});

test('sending the form opens a ticket and shows it', function () {
    $user = $this->depositor();
    $deposit = $this->deposits()->request($user, 'esewa', '1000', 'ABC12345');

    $response = $this->actingAs($user)->post('/support', [
        'category' => 'deposit',
        'item' => $deposit->id,
        'subject' => 'Deposit not added',
        'message' => 'I sent it two days ago.',
        'attachment' => $this->supportPng(),
    ]);

    $ticket = SupportTicket::query()->sole();
    $response->assertRedirect("/support/{$ticket->id}")->assertSessionHasNoErrors();

    $message = $ticket->messages()->sole();

    $this->actingAs($user)->get("/support/{$ticket->id}")->assertOk()->assertInertia(fn ($page) => $page
        ->component('support/show')
        ->where('ticket.subject', 'Deposit not added')
        ->where('ticket.linked.type', 'deposit')
        ->where('ticket.linked.url', '/advertise/funds')
        ->where('ticket.canReply', true)
        ->where('ticket.canClose', true)
        ->has('messages', 1)
        ->where('messages.0.author', 'You')
        ->where('messages.0.attachmentUrl', route('support.attachment', [$ticket, $message]))
        ->missing('messages.0.attachment_path'));

    $this->actingAs($user)->get(route('support.attachment', [$ticket, $message]))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "default-src 'none'");
});

test('form refusals come back on the right field', function () {
    $user = $this->depositor();
    $other = $this->deposits()->request($this->depositor(), 'esewa', '1000', 'ABC12345');

    $this->actingAs($user)->from('/support/new')->post('/support', [
        'category' => 'deposit',
        'item' => $other->id,
        'subject' => 'Hi',
        'message' => 'Hi',
    ])->assertRedirect('/support/new')->assertSessionHasErrors(['item']);

    $this->actingAs($user)->from('/support/new')->post('/support', [
        'category' => 'other',
        'subject' => 'Hi',
        'message' => 'Hi',
        'attachment' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'),
    ])->assertSessionHasErrors(['attachment' => 'The screenshot must be a JPG, PNG or WebP image.']);

    expect(SupportTicket::query()->count())->toBe(0);
});

test('the user’s page never shows internal notes or staff names', function () {
    $staff = $this->supportStaff();
    $staff->forceFill(['name' => 'Staff Person'])->save();
    $user = $this->supportUser();
    $ticket = $this->openTicket($user);
    $this->support()->addNote($staff, $ticket, 'Secret note about this user');
    $this->support()->staffReply($staff, $ticket, 'Public answer');

    $this->actingAs($user)->get("/support/{$ticket->id}")
        ->assertInertia(fn ($page) => $page
            ->has('messages', 2)
            ->where('messages.1.body', 'Public answer')
            ->where('messages.1.author', 'Ellipzo support')
            ->where('messages.1.fromStaff', true))
        ->assertDontSee('Secret note about this user')
        ->assertDontSee('Staff Person');
});

test('another user’s ticket and its files answer 404', function () {
    $owner = $this->supportUser();
    $ticket = $this->support()->open($owner, 'other', 'Mine', 'Mine', null, $this->supportPng());
    $message = $ticket->messages()->sole();
    $intruder = $this->supportUser();

    $this->actingAs($intruder)->get("/support/{$ticket->id}")->assertNotFound();
    $this->actingAs($intruder)->post("/support/{$ticket->id}/reply", ['message' => 'Hi'])->assertNotFound();
    $this->actingAs($intruder)->post("/support/{$ticket->id}/close")->assertNotFound();
    $this->actingAs($intruder)->get(route('support.attachment', [$ticket, $message]))->assertNotFound();

    // A message id from another ticket never opens through this one.
    $intruderTicket = $this->openTicket($intruder);
    $this->actingAs($intruder)->get(route('support.attachment', [$intruderTicket, $message]))->assertNotFound();

    expect($ticket->messages()->count())->toBe(1);
});

test('the user can reply and mark a request as solved', function () {
    $user = $this->supportUser();
    $ticket = $this->openTicket($user);

    $this->actingAs($user)->post("/support/{$ticket->id}/reply", ['message' => 'More details'])
        ->assertRedirect("/support/{$ticket->id}")->assertSessionHasNoErrors();
    $this->actingAs($user)->post("/support/{$ticket->id}/close")->assertRedirect("/support/{$ticket->id}");

    expect($ticket->fresh()->status)->toBe(TicketStatus::Closed)
        ->and($ticket->messages()->count())->toBe(2);
});

test('opening requests is rate limited', function () {
    $user = $this->supportUser();
    config(['support.max_open_per_user' => 50, 'support.max_new_per_day' => 50]);

    foreach (range(1, 5) as $i) {
        $this->actingAs($user)->post('/support', ['category' => 'other', 'subject' => "Q{$i}", 'message' => 'Hi'])->assertRedirect();
    }

    $this->actingAs($user)->post('/support', ['category' => 'other', 'subject' => 'Q6', 'message' => 'Hi'])->assertStatus(429);
});

// ---------------------------------------------------------------
// Staff queue
// ---------------------------------------------------------------

test('the support queue needs support.view', function () {
    $ticket = $this->openTicket($this->supportUser());

    $this->actingAs($this->supportStaff('moderator'))->get('/admin/support')->assertForbidden();
    $this->actingAs($this->supportUser())->get('/admin/support')->assertForbidden();
    $this->actingAs($this->supportUser())->get("/admin/support/{$ticket->id}")->assertForbidden();
});

test('staff see tickets waiting longest first, and can filter', function () {
    $staff = $this->supportStaff();
    $first = $this->supportUser();
    $older = $this->openTicket($first, subject: 'Older');
    $this->travel(2)->hours();
    $newer = $this->openTicket($this->supportUser(), subject: 'Newer');
    $answered = $this->openTicket($this->supportUser(), subject: 'Answered');
    $this->support()->staffReply($staff, $answered, 'Done');

    $this->actingAs($staff)->get('/admin/support')->assertOk()->assertInertia(fn ($page) => $page
        ->component('admin/support/index')
        ->where('filter', 'open')
        ->where('openCount', 2)
        ->where('canRespond', true)
        ->has('tickets', 2)
        ->where('tickets.0.id', $older->id)
        ->where('tickets.0.user.email', $first->email)
        ->where('tickets.0.waitingHours', 2)
        ->where('tickets.1.id', $newer->id));

    $this->actingAs($staff)->get('/admin/support?status=mine')
        ->assertInertia(fn ($page) => $page->has('tickets', 1)->where('tickets.0.id', $answered->id)->where('tickets.0.assignedToViewer', true));

    $this->actingAs($staff)->get('/admin/support?status=answered')
        ->assertInertia(fn ($page) => $page->has('tickets', 1)->where('tickets.0.statusLabel', 'Waiting for the user'));
});

test('staff see the whole thread with notes, the linked item and the user', function () {
    $staff = $this->supportStaff('administrator');
    $user = $this->depositor();
    $deposit = $this->deposits()->request($user, 'esewa', '1000', 'ABC12345');
    $ticket = $this->support()->open($user, 'deposit', 'Deposit missing', 'Please check', $deposit->id, $this->supportPng());
    $this->support()->addNote($staff, $ticket, 'Asked finance');

    $message = $ticket->messages()->oldest('id')->first();

    $this->actingAs($staff)->get("/admin/support/{$ticket->id}")->assertOk()->assertInertia(fn ($page) => $page
        ->component('admin/support/show')
        ->where('ticket.user.email', $user->email)
        ->where('ticket.linked.url', '/admin/deposits?status=all')
        ->where('ticket.otherTickets', 0)
        ->has('messages', 2)
        ->where('messages.0.kind', 'user')
        ->where('messages.0.attachmentUrl', route('admin.support.attachment', [$ticket, $message]))
        ->where('messages.1.kind', 'note')
        ->where('messages.1.body', 'Asked finance'));

    $this->actingAs($staff)->get(route('admin.support.attachment', [$ticket, $message]))->assertOk();

    // A support agent can't open the deposit queue, so gets no link to it.
    $agent = $this->supportStaff();
    $this->actingAs($agent)->get("/admin/support/{$ticket->id}")
        ->assertInertia(fn ($page) => $page->where('ticket.linked.url', null)->where('ticket.linked.label', fn (string $l) => str_contains($l, 'eSewa')));
});

test('staff can assign, reply, note and close from the page', function () {
    $staff = $this->supportStaff();
    $user = $this->supportUser();
    $ticket = $this->openTicket($user);
    $page = "/admin/support/{$ticket->id}";

    $this->actingAs($staff)->from($page)->post("{$page}/assign")->assertRedirect($page)->assertSessionHasNoErrors();
    $this->actingAs($staff)->from($page)->post("{$page}/note", ['note' => 'Looking'])->assertSessionHasNoErrors();
    $this->actingAs($staff)->from($page)->post("{$page}/reply", ['message' => 'Fixed it', 'attachment' => $this->supportPng()])->assertSessionHasNoErrors();
    $this->actingAs($staff)->from($page)->post("{$page}/close")->assertSessionHasNoErrors();

    $ticket->refresh();
    expect($ticket->status)->toBe(TicketStatus::Closed)
        ->and($ticket->assigned_to)->toBe($staff->id)
        ->and($ticket->messages()->count())->toBe(3);
});

test('acting needs support.respond, and refusals show as an error', function () {
    $staff = $this->supportStaff();
    $own = $this->openTicket($staff);
    $ticket = $this->openTicket($this->supportUser());

    $viewer = User::factory()->create();
    $viewer->givePermissionTo('support.view');

    $this->actingAs($viewer)->get("/admin/support/{$ticket->id}")->assertOk()->assertInertia(fn ($page) => $page->where('canRespond', false));
    $this->actingAs($viewer)->post("/admin/support/{$ticket->id}/reply", ['message' => 'Hi'])->assertForbidden();
    $this->actingAs($viewer)->post("/admin/support/{$ticket->id}/close")->assertForbidden();

    $this->actingAs($staff)->from("/admin/support/{$own->id}")->post("/admin/support/{$own->id}/reply", ['message' => 'Hi'])
        ->assertRedirect("/admin/support/{$own->id}")
        ->assertSessionHasErrors(['support' => 'Staff cannot handle their own support request.']);
});
