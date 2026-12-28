<?php

use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Notification\Enums\NotificationType;
use App\Domain\Notification\Notifications\EllipzoNotification;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    config(['campaigns.platform_fee_percent' => '0']);
});

/** @return list<DatabaseNotification> */
function noticesFor(User $user, NotificationType $type): array
{
    return $user->notifications()->where('type', $type->value)->get()->all();
}

function onlyNotice(User $user, NotificationType $type): DatabaseNotification
{
    $notices = noticesFor($user, $type);

    expect($notices)->toHaveCount(1);

    return $notices[0];
}

// ---------------------------------------------------------------
// Tasks
// ---------------------------------------------------------------

test('a worker hears when their task is approved, with the amount and the date it unlocks', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser, '0.50', 3);
    $worker = $this->eligibleUser(accountAgeDays: 60);
    $service = $this->submissionService();

    $submission = $service->approve($advertiser, $service->submit($worker, $campaign, 'proof', null));

    $notice = onlyNotice($worker, NotificationType::SubmissionApproved);
    expect($notice->data['title'])->toBe('Task approved: Follow our page');
    expect($notice->data['body'])->toContain('$0.50 will be ready to withdraw on '.$submission->available_at->format('M j, Y'));
    expect($notice->data['url'])->toBe('/submissions');
});

test('a worker hears when their task is refused, with the reason in the app only', function () {
    Notification::fake();

    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $worker = $this->eligibleUser();
    $service = $this->submissionService();

    $service->reject($advertiser, $service->submit($worker, $campaign, 'proof', null), 'Wrong account');

    Notification::assertSentTo($worker, EllipzoNotification::class, function (EllipzoNotification $n, array $channels) {
        return $n->kind === NotificationType::SubmissionRejected
            && $n->detail === 'Reason: Wrong account'
            && $channels === ['database', 'mail'];
    });
});

test('approved tasks are in-app only by default, so busy workers are not flooded with email', function () {
    Notification::fake();

    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $worker = $this->eligibleUser();
    $service = $this->submissionService();

    $service->approve($advertiser, $service->submit($worker, $campaign, 'proof', null));

    Notification::assertSentTo($worker, EllipzoNotification::class, fn (EllipzoNotification $n, array $channels) => $n->kind === NotificationType::SubmissionApproved && $channels === ['database']);
});

test('the advertiser gets one unread notice per campaign for new proof, not one per worker', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser, '0.50', 5);
    $service = $this->submissionService();

    $service->submit($this->eligibleUser(), $campaign, 'one', null);
    $service->submit($this->eligibleUser(), $campaign, 'two', null);

    $notice = onlyNotice($advertiser, NotificationType::SubmissionReceived);
    expect($notice->data['campaign_id'])->toBe($campaign->id);

    $notice->markAsRead();
    $service->submit($this->eligibleUser(), $campaign, 'three', null);

    expect(noticesFor($advertiser, NotificationType::SubmissionReceived))->toHaveCount(2);
    expect($advertiser->unreadNotifications()->where('type', NotificationType::SubmissionReceived->value)->count())->toBe(1);
});

test('a worker gets one notice for all rewards that finish their hold in one run', function () {
    $advertiser = $this->fundedAdvertiser();
    $first = $this->activeCampaign($advertiser, '0.50', 3);
    $second = $this->activeCampaign($advertiser, '0.25', 3);
    $worker = $this->eligibleUser();
    $service = $this->submissionService();

    $service->approve($advertiser, $service->submit($worker, $first, 'a', null));
    $service->approve($advertiser, $service->submit($worker, $second, 'b', null));

    expect($service->matureDue(now()->addDays(30)))->toBe(2);

    $notice = onlyNotice($worker, NotificationType::RewardAvailable);
    expect($notice->data['title'])->toBe('$0.75 is ready to withdraw');
    expect($notice->data['body'])->toContain('from 2 approved tasks');

    // A second run with nothing new sends nothing more.
    $service->matureDue(now()->addDays(31));
    expect(noticesFor($worker, NotificationType::RewardAvailable))->toHaveCount(1);
});

test('a referrer hears about their referral share when the friend’s reward matures', function () {
    config([
        'campaigns.platform_fee_percent' => '10',
        'campaigns.platform_fee_mode' => 'on_top',
        'referrals.commission_percent' => '5',
        'referrals.commission_days' => 365,
    ]);

    $referrer = $this->eligibleUser();
    $friend = $this->eligibleUser();
    $this->refer($referrer, $friend);

    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser, '1.00', 3);

    $this->earnAndMature($friend, $campaign, $advertiser);

    $notice = onlyNotice($referrer, NotificationType::ReferralCommission);
    expect($notice->data['title'])->toBe('You earned $0.05 from referrals');
    expect($notice->data['url'])->toBe('/referrals');
});

// ---------------------------------------------------------------
// Campaigns
// ---------------------------------------------------------------

test('moderators hear when a campaign waits for review, but not the advertiser even if they are staff', function () {
    $moderator = $this->moderator();
    $advertiser = $this->fundedAdvertiser();
    $advertiser->assignRole('moderator');
    $service = $this->campaignService();

    $campaign = $service->create($advertiser, $this->campaignInput());
    $service->submitForReview($advertiser, $campaign);

    $notice = onlyNotice($moderator, NotificationType::StaffCampaignWaiting);
    expect($notice->data['url'])->toBe("/admin/campaigns/{$campaign->id}");
    expect(noticesFor($advertiser, NotificationType::StaffCampaignWaiting))->toBe([]);
});

test('an advertiser hears when their campaign is approved or sent back', function () {
    $advertiser = $this->fundedAdvertiser();
    $moderator = $this->moderator();
    $service = $this->campaignService();

    $returned = $service->create($advertiser, $this->campaignInput(title: 'First try'));
    $service->submitForReview($advertiser, $returned);
    $service->reject($moderator, $returned, 'Add a clearer proof step.');

    $notice = onlyNotice($advertiser, NotificationType::CampaignReturned);
    expect($notice->data['title'])->toBe('Campaign sent back: First try');
    expect($notice->data['detail'])->toBe('Staff note: Add a clearer proof step.');

    $approved = $service->create($advertiser, $this->campaignInput(title: 'Second try'));
    $service->submitForReview($advertiser, $approved);
    $service->approve($moderator, $approved);

    expect(onlyNotice($advertiser, NotificationType::CampaignApproved)->data['url'])->toBe("/advertise/campaigns/{$approved->id}");
});

test('an advertiser hears when a campaign fills up, but not when they finish it themselves', function () {
    $advertiser = $this->fundedAdvertiser();
    $full = $this->activeCampaign($advertiser, '0.50', 1);
    $service = $this->submissionService();

    $service->approve($advertiser, $service->submit($this->eligibleUser(), $full, 'proof', null));

    expect(onlyNotice($advertiser, NotificationType::CampaignFinished)->data['body'])->toContain('1 of 1 tasks approved');

    $manual = $this->activeCampaign($advertiser, '0.50', 3);
    $this->campaignService()->finish($advertiser, $manual);

    expect(noticesFor($advertiser, NotificationType::CampaignFinished))->toHaveCount(1);
});

test('an advertiser hears when a campaign ends on its end date', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $campaign->forceFill(['ends_at' => now()->subMinute()])->save();

    expect($this->campaignService()->finishEnded())->toBe(1);

    onlyNotice($advertiser, NotificationType::CampaignFinished);
});

// ---------------------------------------------------------------
// Withdrawals
// ---------------------------------------------------------------

test('finance staff hear about a new withdrawal, and the user hears when it is paid', function () {
    $staff = $this->payoutStaff();
    $moderator = $this->moderator();
    [$user] = $this->fundedWithdrawalUser();
    $service = $this->withdrawals();

    $withdrawal = $service->request($user, 'esewa', '9812345678', '5');

    expect(onlyNotice($staff, NotificationType::StaffWithdrawalWaiting)->data['body'])->toContain('$5.00');
    expect($moderator->notifications()->count())->toBe(0);

    $service->claim($staff, $withdrawal);
    $service->markPaid($staff, $withdrawal, 'ESW-123', '667.50');

    $notice = onlyNotice($user, NotificationType::WithdrawalPaid);
    expect($notice->data['title'])->toBe('Withdrawal paid: $5.00');
    expect($notice->data['body'])->toBe('We sent NPR 667.50 ($5.00) to your eSewa account.');
    expect($notice->data['detail'])->toBe('Payment reference: ESW-123');
});

test('the user hears when a withdrawal is refused, by email by default', function () {
    Notification::fake();

    $staff = $this->payoutStaff();
    [$user] = $this->fundedWithdrawalUser();
    $service = $this->withdrawals();

    $withdrawal = $service->request($user, 'esewa', '9812345678', '5');
    $service->reject($staff, $withdrawal, 'The number is not registered.');

    Notification::assertSentTo($user, EllipzoNotification::class, function (EllipzoNotification $n, array $channels) {
        return $n->kind === NotificationType::WithdrawalRejected
            && $n->detail === 'Reason: The number is not registered.'
            && in_array('mail', $channels, true);
    });
});

test('another user whose withdrawal is held because of a shared payout number is told once', function () {
    $this->payoutStaff();
    [$first] = $this->fundedWithdrawalUser();
    [$second] = $this->fundedWithdrawalUser();
    [$third] = $this->fundedWithdrawalUser();
    $service = $this->withdrawals();

    $service->request($first, 'esewa', '9812345678', '5');
    $service->request($second, 'esewa', '9812345678', '5');

    onlyNotice($first, NotificationType::WithdrawalHeld);
    expect(noticesFor($second, NotificationType::WithdrawalHeld))->toBe([]);

    // Still held and not cleared: a third account doesn't repeat the notice.
    $service->request($third, 'esewa', '9812345678', '5');
    expect(noticesFor($first, NotificationType::WithdrawalHeld))->toHaveCount(1);
});

// ---------------------------------------------------------------
// Deposits
// ---------------------------------------------------------------

test('finance staff hear about a deposit, and the advertiser hears when it is added or refused', function () {
    $staff = $this->depositStaff();
    $user = $this->depositor();
    (new WalletAccountProvisioner)->provisionUserAccounts($user);
    $service = $this->deposits();

    $added = $service->request($user, 'esewa', '1335', 'TXN0001');
    expect(onlyNotice($staff, NotificationType::StaffDepositWaiting)->data['body'])->toContain('NPR 1335.00');

    $service->claim($staff, $added);
    $service->approve($staff, $added);

    $notice = onlyNotice($user, NotificationType::DepositApproved);
    expect($notice->data['title'])->toBe('Deposit added: $10.00');
    expect($notice->data['url'])->toBe('/advertise/funds');

    $refused = $service->request($user, 'esewa', '600', 'TXN0002');
    $service->reject($staff, $refused, 'No payment with that ID.');

    expect(onlyNotice($user, NotificationType::DepositRejected)->data['detail'])->toBe('Reason: No payment with that ID.');
});

// ---------------------------------------------------------------
// Safety
// ---------------------------------------------------------------

test('nothing is sent when the action is rolled back', function () {
    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $worker = $this->eligibleUser();
    $submission = $this->submissionService()->submit($worker, $campaign, 'proof', null);

    try {
        DB::transaction(function () use ($advertiser, $submission) {
            $this->submissionService()->approve($advertiser, $submission);

            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
    }

    expect(noticesFor($worker, NotificationType::SubmissionApproved))->toBe([]);
    expect(CampaignSubmission::query()->find($submission->id)->status->value)->toBe('pending');
});

test('a failure while sending never breaks or undoes the action', function () {
    Event::listen(NotificationSending::class, function () {
        throw new RuntimeException('mail server down');
    });

    $advertiser = $this->fundedAdvertiser();
    $campaign = $this->activeCampaign($advertiser);
    $worker = $this->eligibleUser();
    $service = $this->submissionService();

    $approved = $service->approve($advertiser, $service->submit($worker, $campaign, 'proof', null));

    expect($approved->fresh()->status->value)->toBe('approved');
    expect($worker->notifications()->count())->toBe(0);
});
