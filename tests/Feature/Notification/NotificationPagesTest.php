<?php

use App\Domain\Notification\Enums\NotificationType;
use App\Domain\Notification\Notifications\EllipzoNotification;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

function notifyUser(User $user, string $title = 'Withdrawal paid', string $url = '/withdrawals'): void
{
    $user->notify(new EllipzoNotification(NotificationType::WithdrawalPaid, $title, 'We sent it.', $url));
}

function verifiedUser(): User
{
    return User::factory()->create();
}

test('guests are sent to log in', function () {
    $this->get('/notifications')->assertRedirect('/login');
    $this->get('/settings/notifications')->assertRedirect('/login');
});

test('the notifications page lists only the user’s own notices, newest first, and shares the unread count', function () {
    $user = verifiedUser();
    $other = verifiedUser();
    notifyUser($user, 'Older');
    $this->travel(1)->minutes();
    notifyUser($user, 'Newer');
    notifyUser($other, 'Not mine');

    $this->actingAs($user)
        ->get('/notifications')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('notifications/index')
            ->has('items', 2)
            ->where('items.0.title', 'Newer')
            ->where('items.1.title', 'Older')
            ->where('items.0.readAt', null)
            ->where('unreadCount', 2)
            ->where('notifications.unread', 2)
        );

    $this->actingAs($user)
        ->get('/dashboard')
        ->assertInertia(fn (Assert $page) => $page->where('notifications.unread', 2));
});

test('opening a notice marks it read and goes to its page', function () {
    $user = verifiedUser();
    notifyUser($user);
    $notice = $user->notifications()->sole();

    $this->actingAs($user)
        ->post("/notifications/{$notice->id}/open")
        ->assertRedirect('/withdrawals');

    expect($notice->fresh()->read_at)->not->toBeNull();
});

test('a stored link that leaves Ellipzo is never followed', function (string $url) {
    $user = verifiedUser();
    notifyUser($user, url: $url);
    $notice = $user->notifications()->sole();

    $this->actingAs($user)
        ->post("/notifications/{$notice->id}/open")
        ->assertRedirect('/notifications');
})->with(['https://evil.example', '//evil.example', '/\\evil.example', 'javascript:alert(1)', '']);

test('another user’s notice answers 404', function () {
    $owner = verifiedUser();
    notifyUser($owner);
    $notice = $owner->notifications()->sole();

    $this->actingAs(verifiedUser())
        ->post("/notifications/{$notice->id}/open")
        ->assertNotFound();

    expect($notice->fresh()->read_at)->toBeNull();
});

test('mark all as read only touches the user’s own notices', function () {
    $user = verifiedUser();
    $other = verifiedUser();
    notifyUser($user);
    notifyUser($user);
    notifyUser($other);

    $this->actingAs($user)->post('/notifications/read-all')->assertRedirect();

    expect($user->unreadNotifications()->count())->toBe(0);
    expect($other->unreadNotifications()->count())->toBe(1);
});

test('the settings page groups the types a user can get, with their email choices', function () {
    $user = verifiedUser();

    $this->actingAs($user)
        ->get('/settings/notifications')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/notifications')
            ->where('canEmail', true)
            ->where('groups.0.label', 'Earn')
            ->where('groups.0.types.0.type', 'submission_approved')
            ->where('groups.0.types.0.email', false)
            ->where('groups', fn ($groups) => collect($groups)->pluck('label')->doesntContain('Staff'))
        );
});

test('staff see the alerts for the queues they work', function () {
    $staff = $this->payoutStaff();

    $this->actingAs($staff)
        ->get('/settings/notifications')
        ->assertInertia(fn (Assert $page) => $page
            ->where('groups', function ($groups) {
                $staffGroup = collect($groups)->firstWhere('label', 'Staff');

                return $staffGroup !== null
                    && collect($staffGroup['types'])->pluck('type')->sort()->values()->all() === ['staff_deposit_waiting', 'staff_withdrawal_waiting'];
            })
        );
});

test('saving email choices', function () {
    $user = verifiedUser();

    $this->actingAs($user)
        ->patch('/settings/notifications', ['email' => ['withdrawal_paid' => false, 'submission_approved' => true]])
        ->assertRedirect()
        ->assertSessionHas('status', 'notification-preferences-updated');

    $this->actingAs($user)
        ->get('/settings/notifications')
        ->assertInertia(fn (Assert $page) => $page
            ->where('groups.0.types.0.email', true)
            ->where('status', 'notification-preferences-updated')
        );
});

test('email choices must be true or false', function () {
    $this->actingAs(verifiedUser())
        ->patch('/settings/notifications', ['email' => ['withdrawal_paid' => 'maybe']])
        ->assertSessionHasErrors('email.withdrawal_paid');
});
