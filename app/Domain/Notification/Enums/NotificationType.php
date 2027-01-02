<?php

declare(strict_types=1);

namespace App\Domain\Notification\Enums;

/**
 * Every kind of notice Ellipzo sends. Each one always shows on the
 * in-app Notifications page; email is per type and per user.
 *
 * Email defaults: on for the few notices about money or a decision the
 * user is waiting on (a payout paid or refused, a deposit credited or
 * refused, a campaign approved or sent back, a task refused or sent back
 * for changes, a support reply). Off for
 * the ones that can arrive many times a day (each approved task, each
 * reward becoming available, each new submission, each referral share,
 * staff queue alerts), so a busy worker or advertiser isn't flooded and
 * the mail server isn't marked as spam. Users can change any of them.
 *
 * The string values are stored in notifications.type and
 * notification_preferences.type, so never rename one.
 */
enum NotificationType: string
{
    // Earn
    case SubmissionApproved = 'submission_approved';
    case SubmissionRejected = 'submission_rejected';
    case SubmissionRevisionRequested = 'submission_revision_requested';
    case RewardAvailable = 'reward_available';

    // Wallet
    case WithdrawalPaid = 'withdrawal_paid';
    case WithdrawalRejected = 'withdrawal_rejected';
    case WithdrawalHeld = 'withdrawal_held';

    // Advertise
    case CampaignApproved = 'campaign_approved';
    case CampaignReturned = 'campaign_returned';
    case CampaignFinished = 'campaign_finished';
    case SubmissionReceived = 'submission_received';
    case DepositApproved = 'deposit_approved';
    case DepositRejected = 'deposit_rejected';

    // Referrals
    case ReferralCommission = 'referral_commission';

    // Support
    case SupportReplied = 'support_replied';
    case SupportClosed = 'support_closed';

    // Staff queues
    case StaffCampaignWaiting = 'staff_campaign_waiting';
    case StaffWithdrawalWaiting = 'staff_withdrawal_waiting';
    case StaffDepositWaiting = 'staff_deposit_waiting';
    case StaffSupportWaiting = 'staff_support_waiting';

    public function label(): string
    {
        return match ($this) {
            self::SubmissionApproved => 'Task approved',
            self::SubmissionRejected => 'Task not approved',
            self::SubmissionRevisionRequested => 'Changes asked for on a task',
            self::RewardAvailable => 'Reward ready to withdraw',
            self::WithdrawalPaid => 'Withdrawal paid',
            self::WithdrawalRejected => 'Withdrawal refused',
            self::WithdrawalHeld => 'Withdrawal held for a check',
            self::CampaignApproved => 'Campaign approved',
            self::CampaignReturned => 'Campaign sent back',
            self::CampaignFinished => 'Campaign finished',
            self::SubmissionReceived => 'New submission to review',
            self::DepositApproved => 'Deposit added',
            self::DepositRejected => 'Deposit refused',
            self::ReferralCommission => 'Referral earnings',
            self::SupportReplied => 'Support replied to your request',
            self::SupportClosed => 'Support request closed',
            self::StaffCampaignWaiting => 'Campaign waiting for review',
            self::StaffWithdrawalWaiting => 'Withdrawal waiting in the payout queue',
            self::StaffDepositWaiting => 'Deposit waiting in the deposit queue',
            self::StaffSupportWaiting => 'Support request waiting for a reply',
        };
    }

    public function group(): string
    {
        return match ($this) {
            self::SubmissionApproved, self::SubmissionRejected, self::SubmissionRevisionRequested, self::RewardAvailable => 'Earn',
            self::WithdrawalPaid, self::WithdrawalRejected, self::WithdrawalHeld => 'Withdrawals',
            self::CampaignApproved, self::CampaignReturned, self::CampaignFinished,
            self::SubmissionReceived, self::DepositApproved, self::DepositRejected => 'Advertise',
            self::ReferralCommission => 'Referrals',
            self::SupportReplied, self::SupportClosed => 'Support',
            self::StaffCampaignWaiting, self::StaffWithdrawalWaiting, self::StaffDepositWaiting,
            self::StaffSupportWaiting => 'Staff',
        };
    }

    public function emailByDefault(): bool
    {
        return match ($this) {
            self::SubmissionRejected,
            self::SubmissionRevisionRequested,
            self::WithdrawalPaid,
            self::WithdrawalRejected,
            self::WithdrawalHeld,
            self::CampaignApproved,
            self::CampaignReturned,
            self::DepositApproved,
            self::DepositRejected,
            self::SupportReplied => true,
            default => false,
        };
    }

    /** The permission a user needs before this type is shown in their settings. */
    public function staffPermission(): ?string
    {
        return match ($this) {
            self::StaffCampaignWaiting => 'campaigns.moderate',
            self::StaffWithdrawalWaiting => 'withdrawals.approve',
            self::StaffDepositWaiting => 'deposits.approve',
            self::StaffSupportWaiting => 'support.respond',
            default => null,
        };
    }
}
