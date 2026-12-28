<?php

use App\Domain\Notification\Enums\NotificationType;
use App\Domain\Notification\Models\NotificationPreference;
use App\Domain\Notification\Notifications\EllipzoNotification;
use App\Domain\Notification\Services\NotificationPreferences;
use App\Enums\AccountStatus;
use App\Models\User;

function prefs(): NotificationPreferences
{
    return app(NotificationPreferences::class);
}

test('money and decision notices are emailed by default; frequent ones are not', function () {
    $user = User::factory()->create();

    expect(prefs()->wantsEmail($user, NotificationType::WithdrawalPaid))->toBeTrue();
    expect(prefs()->wantsEmail($user, NotificationType::DepositRejected))->toBeTrue();
    expect(prefs()->wantsEmail($user, NotificationType::SubmissionApproved))->toBeFalse();
    expect(prefs()->wantsEmail($user, NotificationType::RewardAvailable))->toBeFalse();
    expect(prefs()->wantsEmail($user, NotificationType::StaffWithdrawalWaiting))->toBeFalse();
});

test('a saved choice wins over the default', function () {
    $user = User::factory()->create();

    prefs()->update($user, [
        NotificationType::WithdrawalPaid->value => false,
        NotificationType::SubmissionApproved->value => true,
    ]);

    expect(prefs()->wantsEmail($user, NotificationType::WithdrawalPaid))->toBeFalse();
    expect(prefs()->wantsEmail($user, NotificationType::SubmissionApproved))->toBeTrue();
    expect(NotificationPreference::query()->where('user_id', $user->id)->count())->toBe(2);
});

test('nobody is emailed at an unverified address or on a closed account', function () {
    $unverified = User::factory()->unverified()->create();
    $closed = User::factory()->create();
    $closed->forceFill(['account_status' => AccountStatus::Closed])->save();

    expect(prefs()->wantsEmail($unverified, NotificationType::WithdrawalPaid))->toBeFalse();
    expect(prefs()->wantsEmail($closed->fresh(), NotificationType::WithdrawalPaid))->toBeFalse();
});

test('staff alert types only exist for staff who can work that queue', function () {
    $this->moderator();
    $user = User::factory()->create();
    $moderator = User::factory()->create();
    $moderator->assignRole('moderator');

    $userTypes = prefs()->typesFor($user);
    $moderatorTypes = prefs()->typesFor($moderator);

    expect($userTypes)->not->toContain(NotificationType::StaffCampaignWaiting);
    expect($moderatorTypes)->toContain(NotificationType::StaffCampaignWaiting);
    expect($moderatorTypes)->not->toContain(NotificationType::StaffWithdrawalWaiting);

    // A non-staff user can't save a staff type or an unknown key.
    prefs()->update($user, ['staff_campaign_waiting' => true, 'made_up' => true]);
    expect(NotificationPreference::query()->where('user_id', $user->id)->count())->toBe(0);
});

test('the notice goes by email only when the user wants it', function () {
    $user = User::factory()->create();

    $paid = new EllipzoNotification(NotificationType::WithdrawalPaid, 'Paid', 'Body', '/withdrawals');
    $approved = new EllipzoNotification(NotificationType::SubmissionApproved, 'Approved', 'Body', '/submissions');

    expect($paid->via($user))->toBe(['database', 'mail']);
    expect($approved->via($user))->toBe(['database']);
    expect($paid->viaConnections())->toBe(['database' => 'sync']);
});

test('emails show user text as typed and never include the free-text detail', function () {
    $user = User::factory()->create(['name' => 'Sita']);

    $notification = new EllipzoNotification(
        NotificationType::CampaignReturned,
        "Campaign sent back: [Win](https://evil.example)\r\nBcc: x",
        'Staff sent "[Win](https://evil.example)" back to you.',
        '/advertise/campaigns/1',
        detail: 'Staff note: visit https://evil.example',
        mailHint: 'You can see what to change on the campaign page.',
    );

    $mail = $notification->toMail($user);
    $text = implode("\n", [...$mail->introLines, ...$mail->outroLines]);

    expect($mail->subject)->toBe('Campaign sent back: [Win](https://evil.example) Bcc: x');
    expect($mail->greeting)->toBe('Hi Sita,');
    expect($text)->toContain('\\[Win\\]\\(https://evil\\.example\\)');
    expect($text)->not->toContain('Staff note');
    expect($mail->actionUrl)->toBe(url('/advertise/campaigns/1'));
});

test('the in-app copy keeps title, body, detail, link and ids', function () {
    $user = User::factory()->create();

    $user->notify(new EllipzoNotification(
        NotificationType::DepositRejected,
        'Deposit refused',
        'Body',
        '/advertise/funds',
        detail: 'Reason: no payment',
        meta: ['deposit_id' => 7],
    ));

    $stored = $user->notifications()->sole();

    expect($stored->type)->toBe('deposit_rejected');
    expect($stored->data)->toBe([
        'title' => 'Deposit refused',
        'body' => 'Body',
        'detail' => 'Reason: no payment',
        'url' => '/advertise/funds',
        'deposit_id' => 7,
    ]);
});
