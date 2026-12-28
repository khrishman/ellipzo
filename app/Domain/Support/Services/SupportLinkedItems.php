<?php

declare(strict_types=1);

namespace App\Domain\Support\Services;

use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Notification\Services\Notifier;
use App\Domain\Support\Enums\TicketLinkType;
use App\Domain\Wallet\Models\DepositRequest;
use App\Domain\Wallet\Models\WithdrawalRequest;
use App\Domain\Wallet\Services\DepositMethodRegistry;
use App\Domain\Wallet\Services\MinorAmount;
use App\Domain\Wallet\Services\PayoutMethodRegistry;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The user's own items a ticket can be linked to: their submissions,
 * withdrawals, deposits and campaigns. Every lookup is scoped to the
 * owner, so a ticket can never point at someone else's item, and staff
 * get a one-line description of what the user linked.
 */
final class SupportLinkedItems
{
    /** How many recent items of each kind the new-request form offers. */
    public const int CHOICES_PER_TYPE = 20;

    public function __construct(
        private readonly PayoutMethodRegistry $payoutMethods,
        private readonly DepositMethodRegistry $depositMethods,
    ) {}

    /**
     * The user's own item of this type, or null when there is no such
     * item or it belongs to someone else.
     */
    public function findOwned(User $user, TicketLinkType $type, string $id): ?Model
    {
        if (preg_match('/^[0-9A-Za-z]{26}$/', $id) !== 1) {
            return null;
        }

        return $this->ownedQuery($user, $type)->whereKey($id)->first();
    }

    /**
     * Recent items of each type for the new-request form.
     *
     * @return array<string, list<array{id: string, label: string}>>
     */
    public function choicesFor(User $user): array
    {
        $choices = [];

        foreach (TicketLinkType::cases() as $type) {
            $choices[$type->value] = $this->ownedQuery($user, $type)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(self::CHOICES_PER_TYPE)
                ->get()
                ->map(fn (Model $item): array => ['id' => (string) $item->getKey(), 'label' => $this->describe($type, $item)])
                ->all();
        }

        return $choices;
    }

    /**
     * A description of the linked item, or null when it can no longer be
     * found. The ticket's owner check already ran when it was opened.
     */
    public function describeLinked(TicketLinkType $type, string $id): ?string
    {
        $item = $this->baseQuery($type)->whereKey($id)->first();

        return $item === null ? null : $this->describe($type, $item);
    }

    /**
     * Where staff can look at the linked item, if they may open that page.
     */
    public function staffUrl(TicketLinkType $type, string $id, User $staff): ?string
    {
        return match ($type) {
            TicketLinkType::Campaign => $staff->can('campaigns.moderate') ? "/admin/campaigns/{$id}" : null,
            TicketLinkType::Submission => $staff->can('campaigns.moderate')
                ? (($campaignId = CampaignSubmission::query()->whereKey($id)->value('campaign_id')) !== null ? "/admin/campaigns/{$campaignId}" : null)
                : null,
            TicketLinkType::Withdrawal => $staff->can('withdrawals.review') ? '/admin/payouts?status=all' : null,
            TicketLinkType::Deposit => $staff->can('deposits.review') ? '/admin/deposits?status=all' : null,
        };
    }

    /**
     * Where the user can see their own linked item.
     */
    public static function userUrl(TicketLinkType $type, string $id): string
    {
        return match ($type) {
            TicketLinkType::Submission => '/submissions',
            TicketLinkType::Withdrawal => '/withdrawals',
            TicketLinkType::Deposit => '/advertise/funds',
            TicketLinkType::Campaign => "/advertise/campaigns/{$id}",
        };
    }

    private function ownedQuery(User $user, TicketLinkType $type): Builder
    {
        $query = $this->baseQuery($type);

        return match ($type) {
            TicketLinkType::Submission => $query->where('worker_id', $user->id),
            TicketLinkType::Campaign => $query->where('advertiser_id', $user->id),
            TicketLinkType::Withdrawal, TicketLinkType::Deposit => $query->where('user_id', $user->id),
        };
    }

    private function baseQuery(TicketLinkType $type): Builder
    {
        return match ($type) {
            TicketLinkType::Submission => CampaignSubmission::query()->with('campaign:id,title'),
            TicketLinkType::Withdrawal => WithdrawalRequest::query(),
            TicketLinkType::Deposit => DepositRequest::query(),
            TicketLinkType::Campaign => Campaign::query(),
        };
    }

    private function describe(TicketLinkType $type, Model $item): string
    {
        $date = $item->created_at?->format('M j, Y') ?? '';

        return match (true) {
            $item instanceof CampaignSubmission => sprintf(
                '"%s", %s, %s',
                $item->campaign?->title ?? 'Task',
                Notifier::usd($item->reward()),
                strtolower($item->status->label()).' ('.$date.')',
            ),
            $item instanceof WithdrawalRequest => sprintf(
                '%s to %s, %s',
                Notifier::usd($item->amount()),
                $this->payoutMethods->find($item->payout_method)?->label ?? $item->payout_method,
                strtolower($item->status->label()).' ('.$date.')',
            ),
            $item instanceof DepositRequest => sprintf(
                '%s %s by %s, %s',
                $item->currency,
                MinorAmount::format($item->amount_minor),
                $this->depositMethods->find($item->deposit_method)?->label ?? $item->deposit_method,
                strtolower($item->status->label()).' ('.$date.')',
            ),
            $item instanceof Campaign => sprintf(
                '"%s", %s (%s)',
                $item->title,
                strtolower($item->status->label()),
                $date,
            ),
            default => $type->value,
        };
    }
}
