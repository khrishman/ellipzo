<?php

declare(strict_types=1);

namespace App\Domain\Offerwall\Services;

use App\Domain\Campaign\Services\CampaignEligibility;
use App\Domain\Offerwall\Contracts\OfferwallProvider;
use App\Domain\Offerwall\Data\OfferwallPostback;
use App\Domain\Offerwall\Enums\OfferwallConversionStatus;
use App\Domain\Offerwall\Models\OfferwallConversion;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Data\PostLedgerEntryCommand;
use App\Domain\Wallet\Data\PostLedgerTransactionCommand;
use App\Domain\Wallet\Enums\LedgerEntryType;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Enums\RelatedEntityType;
use App\Domain\Wallet\Exceptions\InsufficientBalanceException;
use App\Domain\Wallet\Services\LedgerPostingEngine;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The only path by which an offerwall conversion reaches a worker.
 *
 *   postback      -> offerwall_credit    provider clearing (offerwall-<key>) -> worker earning_pending (reward)
 *                                                                             and platform_fee (Ellipzo's share)
 *   hold ends     -> earning_maturity    earning_pending -> earning_available
 *   reversal      -> offerwall_reversal  the credit taken back, while still on hold
 *
 * One provider conversion id is recorded once (unique index), so a
 * repeated postback changes nothing. A worker never gets more than the
 * share of revenue set in config, or more than max_reward_usd per offer.
 */
final class OfferwallService
{
    public function __construct(
        private readonly LedgerPostingEngine $ledgerPostingEngine,
        private readonly WalletAccountProvisioner $walletAccountProvisioner,
        private readonly CampaignEligibility $eligibility,
    ) {}

    /**
     * @return array<string, OfferwallProvider>
     */
    public function providers(): array
    {
        $providers = [];

        foreach ((array) config('offerwalls.providers', []) as $key => $definition) {
            $class = is_array($definition) ? ($definition['class'] ?? null) : null;

            if (is_string($class) && is_subclass_of($class, OfferwallProvider::class)) {
                $providers[(string) $key] = app($class);
            }
        }

        return $providers;
    }

    public function provider(string $key): ?OfferwallProvider
    {
        return $this->providers()[$key] ?? null;
    }

    /**
     * @return array<string, OfferwallProvider>
     */
    public function readyProviders(): array
    {
        return array_filter($this->providers(), fn (OfferwallProvider $p): bool => $p->isReady());
    }

    /**
     * Records one verified postback. Safe to call again with the same one.
     */
    public function handle(OfferwallProvider $provider, OfferwallPostback $postback): ?OfferwallConversion
    {
        try {
            return DB::transaction(fn () => OfferwallWriteContext::run(fn () => $postback->reversal
                ? $this->reverse($provider, $postback)
                : $this->credit($provider, $postback)));
        } catch (UniqueConstraintViolationException) {
            // The same conversion arrived twice at once: the other one won.
            return OfferwallConversion::query()->where('provider', $provider->key())->where('transaction_id', $postback->transactionId)->first();
        }
    }

    /**
     * Releases rewards whose hold has ended. Returns how many.
     */
    public function matureDue(int $limit = 500): int
    {
        $due = OfferwallConversion::query()
            ->where('status', OfferwallConversionStatus::Held->value)
            ->where('matures_at', '<=', Carbon::now())
            ->orderBy('matures_at')
            ->limit(max(1, $limit))
            ->pluck('id');

        $count = 0;

        foreach ($due as $id) {
            try {
                DB::transaction(fn () => OfferwallWriteContext::run(function () use ($id, &$count): void {
                    $row = OfferwallConversion::query()->whereKey($id)->lockForUpdate()->first();

                    if ($row === null || $row->status !== OfferwallConversionStatus::Held || $row->user_id === null) {
                        return;
                    }

                    $accounts = $this->walletAccountProvisioner->provisionUserAccountsWithinTransaction(User::query()->findOrFail($row->user_id));
                    $reward = Money::fromAtomic($row->reward_atomic, Currency::USD);

                    $posted = $this->ledgerPostingEngine->post(new PostLedgerTransactionCommand(
                        type: LedgerTransactionType::EarningMaturity,
                        businessReference: LedgerTransactionType::EarningMaturity->value.':offerwall:'.$row->id,
                        correlationId: (string) Str::uuid(),
                        description: 'Offer reward available',
                        actor: null,
                        relatedEntityType: RelatedEntityType::OfferwallConversion,
                        relatedEntityId: $row->id,
                        entries: [
                            new PostLedgerEntryCommand($accounts->earningPending->id, LedgerEntryType::Debit, $reward),
                            new PostLedgerEntryCommand($accounts->earningAvailable->id, LedgerEntryType::Credit, $reward),
                        ],
                    ));

                    $row->status = OfferwallConversionStatus::Available;
                    $row->maturity_transaction_id = $posted->transaction->id;
                    $row->save();
                    $count++;
                }));
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $count;
    }

    private function credit(OfferwallProvider $provider, OfferwallPostback $postback): OfferwallConversion
    {
        $existing = OfferwallConversion::query()
            ->where('provider', $provider->key())
            ->where('transaction_id', $postback->transactionId)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $user = User::query()->find($postback->userId);

        $row = new OfferwallConversion;
        $row->provider = $provider->key();
        $row->transaction_id = $postback->transactionId;
        $row->user_id = $user?->id;
        $row->offer_name = $postback->offerName;
        $row->revenue_atomic = $postback->revenueAtomic;

        $shareCap = intdiv($postback->revenueAtomic * max(0, min(100, (int) config('offerwalls.max_user_share_percent', 80))), 100);
        $maxReward = Money::fromDecimalString((string) config('offerwalls.max_reward_usd', '50.00'), Currency::USD)->atomic();
        $reward = min($postback->rewardAtomic, $shareCap);

        $problem = match (true) {
            $user === null => 'No Ellipzo account has this user id.',
            $this->eligibility->workerProblem($user) !== null => 'This account can\'t earn right now.',
            $postback->rewardAtomic > $maxReward => 'The reward is above the most one offer may pay.',
            $reward <= 0 => 'Nothing was left for the worker at the configured share.',
            default => null,
        };

        if ($problem !== null) {
            $row->reward_atomic = 0;
            $row->fee_atomic = 0;
            $row->status = OfferwallConversionStatus::Rejected;
            $row->note = $problem;
            $row->save();

            return $row;
        }

        $fee = $postback->revenueAtomic - $reward;
        $row->reward_atomic = $reward;
        $row->fee_atomic = $fee;
        $row->status = OfferwallConversionStatus::Held;
        $row->matures_at = Carbon::now()->addDays($this->holdDaysFor($user));
        $row->note = $reward < $postback->rewardAtomic ? 'Reward capped at the configured share of revenue.' : null;
        $row->save();

        $accounts = $this->walletAccountProvisioner->provisionUserAccountsWithinTransaction($user);
        $clearing = $this->walletAccountProvisioner->providerClearingAccount('offerwall-'.$provider->key());

        $entries = [
            new PostLedgerEntryCommand($clearing->id, LedgerEntryType::Debit, Money::fromAtomic($postback->revenueAtomic, Currency::USD)),
            new PostLedgerEntryCommand($accounts->earningPending->id, LedgerEntryType::Credit, Money::fromAtomic($reward, Currency::USD)),
        ];

        if ($fee > 0) {
            $entries[] = new PostLedgerEntryCommand($this->walletAccountProvisioner->platformFeeAccount()->id, LedgerEntryType::Credit, Money::fromAtomic($fee, Currency::USD));
        }

        $posted = $this->ledgerPostingEngine->post(new PostLedgerTransactionCommand(
            type: LedgerTransactionType::OfferwallCredit,
            businessReference: LedgerTransactionType::OfferwallCredit->value.':'.$row->id,
            correlationId: (string) Str::uuid(),
            description: 'Offer completed: '.($postback->offerName ?? $provider->label()),
            actor: null,
            relatedEntityType: RelatedEntityType::OfferwallConversion,
            relatedEntityId: $row->id,
            entries: $entries,
        ));

        $row->credit_transaction_id = $posted->transaction->id;
        $row->save();

        return $row;
    }

    private function reverse(OfferwallProvider $provider, OfferwallPostback $postback): ?OfferwallConversion
    {
        $row = OfferwallConversion::query()
            ->where('provider', $provider->key())
            ->where('transaction_id', $postback->transactionId)
            ->lockForUpdate()
            ->first();

        if ($row === null || ! in_array($row->status, [OfferwallConversionStatus::Held, OfferwallConversionStatus::Available], true)) {
            return $row;
        }

        if ($row->status === OfferwallConversionStatus::Available || $row->user_id === null) {
            $row->status = OfferwallConversionStatus::ReversedLate;
            $row->note = 'The provider reversed this offer after the reward was released. Nothing was taken back automatically.';
            $row->save();

            return $row;
        }

        $accounts = $this->walletAccountProvisioner->provisionUserAccountsWithinTransaction(User::query()->findOrFail($row->user_id));
        $clearing = $this->walletAccountProvisioner->providerClearingAccount('offerwall-'.$provider->key());

        $entries = [
            new PostLedgerEntryCommand($accounts->earningPending->id, LedgerEntryType::Debit, Money::fromAtomic($row->reward_atomic, Currency::USD)),
            new PostLedgerEntryCommand($clearing->id, LedgerEntryType::Credit, Money::fromAtomic($row->revenue_atomic, Currency::USD)),
        ];

        if ($row->fee_atomic > 0) {
            $entries[] = new PostLedgerEntryCommand($this->walletAccountProvisioner->platformFeeAccount()->id, LedgerEntryType::Debit, Money::fromAtomic($row->fee_atomic, Currency::USD));
        }

        try {
            $posted = $this->ledgerPostingEngine->post(new PostLedgerTransactionCommand(
                type: LedgerTransactionType::OfferwallReversal,
                businessReference: LedgerTransactionType::OfferwallReversal->value.':'.$row->id,
                correlationId: (string) Str::uuid(),
                description: 'Offer reversed by the provider',
                actor: null,
                relatedEntityType: RelatedEntityType::OfferwallConversion,
                relatedEntityId: $row->id,
                entries: $entries,
            ));
        } catch (InsufficientBalanceException) {
            $row->status = OfferwallConversionStatus::ReversedLate;
            $row->note = 'The provider reversed this offer, but the money could not be taken back automatically.';
            $row->save();

            return $row;
        }

        $row->status = OfferwallConversionStatus::Reversed;
        $row->reversal_transaction_id = $posted->transaction->id;
        $row->save();

        return $row;
    }

    private function holdDaysFor(User $user): int
    {
        $young = $user->created_at !== null
            && $user->created_at->gt(Carbon::now()->subDays(max(0, (int) config('offerwalls.new_account_days', 30))));

        return max(0, (int) config($young ? 'offerwalls.new_account_hold_days' : 'offerwalls.hold_days', 14));
    }
}
