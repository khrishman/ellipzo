<?php

declare(strict_types=1);

namespace App\Domain\Notification\Services;

use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Notification\Enums\NotificationType;
use App\Domain\Notification\Notifications\EllipzoNotification;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Support\Models\SupportTicket;
use App\Domain\Wallet\Models\DepositRequest;
use App\Domain\Wallet\Models\WithdrawalRequest;
use App\Domain\Wallet\Services\DepositMethodRegistry;
use App\Domain\Wallet\Services\MinorAmount;
use App\Domain\Wallet\Services\PayoutMethodRegistry;
use App\Domain\Wallet\Services\WithdrawalService;
use App\Enums\AccountStatus;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Throwable;

/**
 * Writes the notices for things that happen to a user's tasks, money and
 * campaigns. The services call it inside their own transactions; nothing
 * is sent until that transaction commits, so a rolled-back action never
 * sends a notice, and a failure here is logged but never undoes or
 * breaks the action itself.
 */
final class Notifier
{
    public function __construct(
        private readonly PayoutMethodRegistry $payoutMethods,
        private readonly DepositMethodRegistry $depositMethods,
    ) {}

    // ---------------------------------------------------------------
    // Earn
    // ---------------------------------------------------------------

    public function submissionApproved(CampaignSubmission $submission, Campaign $campaign): void
    {
        $title = $campaign->title;
        $amount = self::usd($submission->workerAmount());
        $workerId = $submission->worker_id;
        $availableAt = $submission->available_at;
        $how = $submission->auto_approved ? ' because the advertiser did not review it in time' : '';

        $this->send($workerId, function (User $worker) use ($title, $amount, $availableAt, $how): EllipzoNotification {
            $when = $availableAt !== null ? ' on '.self::date($availableAt, $worker) : ' after its hold period';

            return new EllipzoNotification(
                NotificationType::SubmissionApproved,
                "Task approved: {$title}",
                "Your proof for \"{$title}\" was approved{$how}. {$amount} will be ready to withdraw{$when}.",
                '/submissions',
            );
        });
    }

    public function submissionRejected(CampaignSubmission $submission, Campaign $campaign): void
    {
        $title = $campaign->title;

        $this->send($submission->worker_id, fn (): EllipzoNotification => new EllipzoNotification(
            NotificationType::SubmissionRejected,
            "Task not approved: {$title}",
            "Your proof for \"{$title}\" was not approved, so no reward was added.",
            '/submissions',
            detail: $submission->rejection_reason !== null ? 'Reason: '.$submission->rejection_reason : null,
            mailHint: 'You can see the reason on your Submissions page.',
        ));
    }

    public function submissionRevisionRequested(CampaignSubmission $submission, Campaign $campaign): void
    {
        $title = $campaign->title;
        $dueAt = $submission->revision_due_at;

        $this->send($submission->worker_id, function (User $worker) use ($title, $dueAt, $submission): EllipzoNotification {
            $by = $dueAt !== null ? ' by '.self::date($dueAt, $worker) : '';

            return new EllipzoNotification(
                NotificationType::SubmissionRevisionRequested,
                "Changes asked for: {$title}",
                "The advertiser asked you to change your proof for \"{$title}\". Send new proof{$by} to keep your place.",
                '/submissions',
                detail: $submission->revision_note !== null ? 'What to change: '.$submission->revision_note : null,
                mailHint: 'You can see what to change on your Submissions page.',
            );
        });
    }

    /**
     * One notice per worker for a batch of rewards that finished their
     * hold together.
     */
    public function rewardsAvailable(int $workerId, Money $total, int $tasks): void
    {
        $amount = self::usd($total);
        $from = $tasks === 1 ? '1 approved task' : "{$tasks} approved tasks";

        $this->send($workerId, fn (): EllipzoNotification => new EllipzoNotification(
            NotificationType::RewardAvailable,
            "{$amount} is ready to withdraw",
            "{$amount} from {$from} finished its hold and is now in your available balance.",
            '/withdrawals',
        ));
    }

    // ---------------------------------------------------------------
    // Withdrawals
    // ---------------------------------------------------------------

    public function withdrawalRequested(WithdrawalRequest $withdrawal): void
    {
        $amount = self::usd($withdrawal->amount());
        $method = $this->payoutLabel($withdrawal);
        $held = $withdrawal->isHeldForReview() ? ' It is held for a check because the payout account is shared.' : '';

        $this->staff(
            'withdrawals.approve',
            $withdrawal->user_id,
            fn (): EllipzoNotification => new EllipzoNotification(
                NotificationType::StaffWithdrawalWaiting,
                'New withdrawal request',
                "A withdrawal of {$amount} to {$method} is waiting in the payout queue.{$held}",
                '/admin/payouts',
                meta: ['withdrawal_id' => $withdrawal->id],
            ),
        );
    }

    public function withdrawalHeld(WithdrawalRequest $withdrawal): void
    {
        $amount = self::usd($withdrawal->amount());
        $method = $this->payoutLabel($withdrawal);

        $this->send($withdrawal->user_id, fn (): EllipzoNotification => new EllipzoNotification(
            NotificationType::WithdrawalHeld,
            'Your withdrawal needs a check',
            "Staff need to check your withdrawal of {$amount} to {$method} before it can be paid. You don't need to do anything now.",
            '/withdrawals',
            mailHint: 'You can see why on your Withdrawals page.',
            meta: ['withdrawal_id' => $withdrawal->id],
        ));
    }

    public function withdrawalPaid(WithdrawalRequest $withdrawal): void
    {
        $amount = self::usd($withdrawal->amount());
        $method = $this->payoutLabel($withdrawal);
        $sent = $withdrawal->payout_amount_minor !== null && $withdrawal->payout_currency !== null
            ? "{$withdrawal->payout_currency} ".WithdrawalService::formatPayoutMinor($withdrawal->payout_amount_minor, $withdrawal->payout_decimals ?? 2)." ({$amount})"
            : $amount;

        $this->send($withdrawal->user_id, fn (): EllipzoNotification => new EllipzoNotification(
            NotificationType::WithdrawalPaid,
            "Withdrawal paid: {$amount}",
            "We sent {$sent} to your {$method} account.",
            '/withdrawals',
            detail: $withdrawal->external_reference !== null ? 'Payment reference: '.$withdrawal->external_reference : null,
            meta: ['withdrawal_id' => $withdrawal->id],
        ));
    }

    public function withdrawalRejected(WithdrawalRequest $withdrawal): void
    {
        $amount = self::usd($withdrawal->amount());
        $method = $this->payoutLabel($withdrawal);

        $this->send($withdrawal->user_id, fn (): EllipzoNotification => new EllipzoNotification(
            NotificationType::WithdrawalRejected,
            'Withdrawal refused',
            "Your withdrawal of {$amount} to {$method} was refused. The money is back in your available balance.",
            '/withdrawals',
            detail: $withdrawal->rejection_reason !== null ? 'Reason: '.$withdrawal->rejection_reason : null,
            mailHint: 'You can see the reason on your Withdrawals page.',
            meta: ['withdrawal_id' => $withdrawal->id],
        ));
    }

    // ---------------------------------------------------------------
    // Campaigns
    // ---------------------------------------------------------------

    public function campaignSubmittedForReview(Campaign $campaign): void
    {
        $title = $campaign->title;

        $this->staff(
            'campaigns.moderate',
            $campaign->advertiser_id,
            fn (): EllipzoNotification => new EllipzoNotification(
                NotificationType::StaffCampaignWaiting,
                'Campaign waiting for review',
                "\"{$title}\" is waiting for approval.",
                "/admin/campaigns/{$campaign->id}",
                meta: ['campaign_id' => $campaign->id],
            ),
        );
    }

    public function campaignApproved(Campaign $campaign): void
    {
        $title = $campaign->title;

        $this->send($campaign->advertiser_id, fn (): EllipzoNotification => new EllipzoNotification(
            NotificationType::CampaignApproved,
            "Campaign approved: {$title}",
            "\"{$title}\" is approved and its budget is reserved. Workers can now find it, from its start time if you set one.",
            "/advertise/campaigns/{$campaign->id}",
            meta: ['campaign_id' => $campaign->id],
        ));
    }

    public function campaignReturned(Campaign $campaign): void
    {
        $title = $campaign->title;

        $this->send($campaign->advertiser_id, fn (): EllipzoNotification => new EllipzoNotification(
            NotificationType::CampaignReturned,
            "Campaign sent back: {$title}",
            "Staff sent \"{$title}\" back to you as a draft. Make the changes they asked for, then send it again.",
            "/advertise/campaigns/{$campaign->id}",
            detail: $campaign->review_note !== null ? 'Staff note: '.$campaign->review_note : null,
            mailHint: 'You can see what to change on the campaign page.',
            meta: ['campaign_id' => $campaign->id],
        ));
    }

    public function campaignFinished(Campaign $campaign): void
    {
        $title = $campaign->title;
        $approved = $campaign->approved_count;
        $slots = $campaign->slots;

        $this->send($campaign->advertiser_id, fn (): EllipzoNotification => new EllipzoNotification(
            NotificationType::CampaignFinished,
            "Campaign finished: {$title}",
            "\"{$title}\" has finished with {$approved} of {$slots} tasks approved. Budget for slots nobody took is back in your advertising balance.",
            "/advertise/campaigns/{$campaign->id}",
            meta: ['campaign_id' => $campaign->id],
        ));
    }

    /**
     * Skipped while the advertiser still has an unread notice for the same
     * campaign, so a campaign with 100 slots doesn't make 100 notices.
     */
    public function submissionReceived(Campaign $campaign): void
    {
        $title = $campaign->title;
        $campaignId = $campaign->id;

        $this->send($campaign->advertiser_id, function (User $advertiser) use ($title, $campaignId): ?EllipzoNotification {
            $alreadyWaiting = $advertiser->unreadNotifications()
                ->where('type', NotificationType::SubmissionReceived->value)
                ->where('data->campaign_id', $campaignId)
                ->exists();

            if ($alreadyWaiting) {
                return null;
            }

            return new EllipzoNotification(
                NotificationType::SubmissionReceived,
                "New proof to review: {$title}",
                "Workers sent proof for \"{$title}\". Approve or refuse it so they get paid on time.",
                '/advertise/reviews',
                meta: ['campaign_id' => $campaignId],
            );
        });
    }

    // ---------------------------------------------------------------
    // Deposits
    // ---------------------------------------------------------------

    public function depositRequested(DepositRequest $deposit): void
    {
        $sent = $deposit->currency.' '.MinorAmount::format($deposit->amount_minor);
        $method = $this->depositLabel($deposit);

        $this->staff(
            'deposits.approve',
            $deposit->user_id,
            fn (): EllipzoNotification => new EllipzoNotification(
                NotificationType::StaffDepositWaiting,
                'New deposit to check',
                "A deposit of {$sent} by {$method} is waiting in the deposit queue.",
                '/admin/deposits',
                meta: ['deposit_id' => $deposit->id],
            ),
        );
    }

    public function depositApproved(DepositRequest $deposit): void
    {
        $credited = $deposit->creditedAmount();
        $amount = $credited !== null ? self::usd($credited) : 'The money';
        $method = $this->depositLabel($deposit);
        $sent = $deposit->currency.' '.MinorAmount::format($deposit->received_amount_minor ?? $deposit->amount_minor);

        $this->send($deposit->user_id, fn (): EllipzoNotification => new EllipzoNotification(
            NotificationType::DepositApproved,
            $credited !== null ? "Deposit added: {$amount}" : 'Deposit added',
            "{$amount} from your {$method} deposit of {$sent} is now in your advertising balance.",
            '/advertise/funds',
            meta: ['deposit_id' => $deposit->id],
        ));
    }

    public function depositRejected(DepositRequest $deposit): void
    {
        $sent = $deposit->currency.' '.MinorAmount::format($deposit->amount_minor);
        $method = $this->depositLabel($deposit);

        $this->send($deposit->user_id, fn (): EllipzoNotification => new EllipzoNotification(
            NotificationType::DepositRejected,
            'Deposit refused',
            "Your {$method} deposit of {$sent} was refused, so nothing was added to your balance.",
            '/advertise/funds',
            detail: $deposit->rejection_reason !== null ? 'Reason: '.$deposit->rejection_reason : null,
            mailHint: 'You can see the reason on your Funds page.',
            meta: ['deposit_id' => $deposit->id],
        ));
    }

    // ---------------------------------------------------------------
    // Referrals
    // ---------------------------------------------------------------

    public function referralEarnings(int $referrerId, Money $total, int $tasks): void
    {
        $amount = self::usd($total);
        $from = $tasks === 1 ? 'a task' : "{$tasks} tasks";

        $this->send($referrerId, fn (): EllipzoNotification => new EllipzoNotification(
            NotificationType::ReferralCommission,
            "You earned {$amount} from referrals",
            "Friends you invited finished {$from}, and your share of {$amount} is in your available balance.",
            '/referrals',
        ));
    }

    // ---------------------------------------------------------------
    // Support
    // ---------------------------------------------------------------

    public function supportTicketOpened(SupportTicket $ticket): void
    {
        $subject = $ticket->subject;
        $reference = $ticket->reference();
        $ticketId = $ticket->id;

        $this->staff(
            'support.respond',
            $ticket->user_id,
            fn (): EllipzoNotification => new EllipzoNotification(
                NotificationType::StaffSupportWaiting,
                'New support request',
                "Request {$reference} \"{$subject}\" is waiting for a reply.",
                "/admin/support/{$ticketId}",
                meta: ['ticket_id' => $ticketId],
            ),
        );
    }

    /**
     * Tells the assigned staff member, or every support staff member when
     * nobody has the ticket yet. Skipped for anyone who still has an
     * unread notice for the same ticket, so a chatty thread doesn't make
     * a notice per message.
     */
    public function supportUserReplied(SupportTicket $ticket): void
    {
        $subject = $ticket->subject;
        $reference = $ticket->reference();
        $ticketId = $ticket->id;

        $build = function (User $member) use ($subject, $reference, $ticketId): ?EllipzoNotification {
            $alreadyWaiting = $member->unreadNotifications()
                ->where('type', NotificationType::StaffSupportWaiting->value)
                ->where('data->ticket_id', $ticketId)
                ->exists();

            if ($alreadyWaiting) {
                return null;
            }

            return new EllipzoNotification(
                NotificationType::StaffSupportWaiting,
                'Support request needs a reply',
                "The user replied on request {$reference} \"{$subject}\".",
                "/admin/support/{$ticketId}",
                meta: ['ticket_id' => $ticketId],
            );
        };

        if ($ticket->assigned_to !== null && $ticket->assigned_to !== $ticket->user_id) {
            $assigneeId = $ticket->assigned_to;

            $this->send($assigneeId, function (User $assignee) use ($build): ?EllipzoNotification {
                // Someone who lost the role, or was suspended, since
                // taking the ticket is not told about it any more.
                if (! $assignee->can('support.respond')
                    || ! in_array($assignee->account_status, [AccountStatus::Active, AccountStatus::Limited], true)
                ) {
                    return null;
                }

                return $build($assignee);
            });

            return;
        }

        $this->staff('support.respond', $ticket->user_id, $build);
    }

    public function supportReplied(SupportTicket $ticket): void
    {
        $subject = $ticket->subject;
        $reference = $ticket->reference();
        $ticketId = $ticket->id;

        $this->send($ticket->user_id, fn (): EllipzoNotification => new EllipzoNotification(
            NotificationType::SupportReplied,
            'Support replied to your request',
            "Our team replied to your request {$reference} \"{$subject}\".",
            "/support/{$ticketId}",
            mailHint: 'Open the request on Ellipzo to read the reply and answer it.',
            meta: ['ticket_id' => $ticketId],
        ));
    }

    public function supportClosed(SupportTicket $ticket): void
    {
        $subject = $ticket->subject;
        $reference = $ticket->reference();
        $ticketId = $ticket->id;
        $days = max(0, (int) config('support.reopen_days', 7));

        $this->send($ticket->user_id, fn (): EllipzoNotification => new EllipzoNotification(
            NotificationType::SupportClosed,
            'Support request closed',
            "Our team closed your request {$reference} \"{$subject}\". If it isn't solved, you can reply within {$days} days to open it again.",
            "/support/{$ticketId}",
            meta: ['ticket_id' => $ticketId],
        ));
    }

    // ---------------------------------------------------------------
    // Sending
    // ---------------------------------------------------------------

    /**
     * @param  callable(User): ?EllipzoNotification  $build  Runs after commit; return null to skip.
     */
    private function send(int $userId, callable $build): void
    {
        DB::afterCommit(function () use ($userId, $build): void {
            try {
                $user = User::query()->find($userId);

                if ($user === null) {
                    return;
                }

                $notification = $build($user);

                if ($notification !== null) {
                    $user->notify($notification);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    /**
     * Tells every active staff member who can work the queue, apart from
     * the person the item belongs to (staff can't process their own).
     *
     * @param  callable(User): ?EllipzoNotification  $build  Return null to skip that member.
     */
    private function staff(string $permission, int $exceptUserId, callable $build): void
    {
        DB::afterCommit(function () use ($permission, $exceptUserId, $build): void {
            try {
                // User::permission() throws for a permission that was never
                // seeded; with nobody able to act there is nobody to tell.
                if (! Permission::query()->where('name', $permission)->where('guard_name', 'web')->exists()) {
                    return;
                }

                $staff = User::permission($permission)
                    ->where('users.id', '!=', $exceptUserId)
                    ->whereIn('account_status', [AccountStatus::Active->value, AccountStatus::Limited->value])
                    ->get();

                foreach ($staff as $member) {
                    try {
                        $notification = $build($member);

                        if ($notification !== null) {
                            $member->notify($notification);
                        }
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    // ---------------------------------------------------------------
    // Formatting
    // ---------------------------------------------------------------

    /** "$0.50", or "$0.0025" when a share is under a cent. */
    public static function usd(Money $money): string
    {
        $decimal = Money::fromAtomic($money->atomic(), Currency::USD)->toDecimalString();
        [$whole, $fraction] = explode('.', ltrim($decimal, '-'));
        $fraction = rtrim($fraction, '0');
        $fraction = str_pad($fraction, 2, '0');

        return ($money->isNegative() ? '-' : '').'$'.number_format((int) $whole).'.'.$fraction;
    }

    private static function date(Carbon $at, User $user): string
    {
        $zone = $user->profile?->timezone;

        if (! is_string($zone) || ! in_array($zone, timezone_identifiers_list(), true)) {
            $zone = (string) config('app.timezone', 'UTC');
        }

        return $at->copy()->setTimezone($zone)->format('M j, Y');
    }

    private function payoutLabel(WithdrawalRequest $withdrawal): string
    {
        return $this->payoutMethods->find($withdrawal->payout_method)?->label ?? $withdrawal->payout_method;
    }

    private function depositLabel(DepositRequest $deposit): string
    {
        return $this->depositMethods->find($deposit->deposit_method)?->label ?? $deposit->deposit_method;
    }
}
