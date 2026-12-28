<?php

declare(strict_types=1);

namespace App\Domain\Referral\Services;

use App\Domain\Campaign\Models\Campaign;
use App\Domain\Campaign\Models\CampaignSubmission;
use App\Domain\Referral\Enums\ReferralDisqualifiedReason;
use App\Domain\Referral\Models\Referral;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Data\PostLedgerEntryCommand;
use App\Domain\Wallet\Data\PostLedgerTransactionCommand;
use App\Domain\Wallet\Enums\LedgerEntryType;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Enums\RelatedEntityType;
use App\Domain\Wallet\Exceptions\InsufficientBalanceException;
use App\Domain\Wallet\Exceptions\LedgerInvariantViolationException;
use App\Domain\Wallet\Services\LedgerPostingEngine;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pays a referrer their share when a referred friend's task reward
 * finishes its hold period:
 *
 *   referral_commission   platform platform_fee -> referrer earning_available
 *
 * Paying at maturity means the commission waits out the same 7 or 14 day
 * hold as the reward it comes from, and a reward that never matures
 * never pays commission. The amount is commission_bps of the friend's
 * reward, capped at Ellipzo's platform fee on that task, so it always
 * comes out of money Ellipzo earned on the same task and the friend's
 * reward is never touched.
 *
 * No commission is paid when the referral is disqualified or past its
 * end date, when the referrer is suspended or closed, when the referrer
 * is the advertiser who paid for the task (that would be a refund of
 * their own fee), or when the referrer and the friend withdraw to the
 * same payout number, which also disqualifies the referral for good.
 *
 * Runs inside SubmissionService::matureDue()'s transaction, after the
 * submission row is locked. The posting runs in its own savepoint: if it
 * fails for lack of platform fee balance, the friend's reward still
 * matures and only the commission is skipped.
 */
final class ReferralCommissions
{
    public function __construct(
        private readonly LedgerPostingEngine $engine,
        private readonly WalletAccountProvisioner $provisioner,
    ) {}

    /** The commission paid for this submission, or null if none was. */
    public function payForMaturedSubmission(CampaignSubmission $submission): ?Money
    {
        if (DB::transactionLevel() < 1) {
            throw new LedgerInvariantViolationException('Referral commission must be posted inside the maturity transaction.');
        }

        $referral = Referral::query()->where('referred_id', $submission->worker_id)->lockForUpdate()->first();

        if ($referral === null) {
            return null;
        }

        $approvedAt = $submission->reviewed_at ?? Carbon::now();

        if (! $referral->paysCommissionAt($approvedAt)) {
            return null;
        }

        $referrer = User::query()->find($referral->referrer_id);

        if ($referrer === null || $referrer->account_status->blocksProtectedRoutes()) {
            return null;
        }

        $advertiserId = Campaign::query()->whereKey($submission->campaign_id)->value('advertiser_id');

        if ((int) $advertiserId === $referrer->id) {
            return null;
        }

        if ($this->sharePayoutAccount($referrer->id, $submission->worker_id)) {
            $referral->disqualified_at = Carbon::now();
            $referral->disqualified_reason = ReferralDisqualifiedReason::SharedPayoutAccount;
            $referral->save();

            return null;
        }

        $amount = self::commissionFor($submission, $referral->commission_bps);

        if (! $amount->isPositive()) {
            return null;
        }

        $accounts = $this->provisioner->provisionUserAccountsWithinTransaction($referrer);

        try {
            $posted = $this->engine->post(new PostLedgerTransactionCommand(
                type: LedgerTransactionType::ReferralCommission,
                businessReference: 'referral_commission:submission:'.$submission->id,
                correlationId: (string) Str::uuid(),
                description: 'Referral earnings',
                actor: null,
                relatedEntityType: RelatedEntityType::Referral,
                relatedEntityId: $referral->id,
                entries: [
                    new PostLedgerEntryCommand($this->provisioner->platformFeeAccount()->id, LedgerEntryType::Debit, $amount),
                    new PostLedgerEntryCommand($accounts->earningAvailable->id, LedgerEntryType::Credit, $amount),
                ],
            ));
        } catch (InsufficientBalanceException) {
            Log::warning('Referral commission skipped: not enough platform fee balance.', [
                'referral_id' => $referral->id,
                'submission_id' => $submission->id,
                'amount' => $amount->toDecimalString(),
            ]);

            return null;
        }

        if (! $posted->wasReplay) {
            $referral->commission_earned_atomic += $amount->atomic();
            $referral->save();
        }

        return $amount;
    }

    /**
     * commission_bps of the worker's reward, rounded down, and never more
     * than the platform fee Ellipzo charged on the same task.
     */
    public static function commissionFor(CampaignSubmission $submission, int $commissionBps): Money
    {
        $share = intdiv($submission->worker_amount_atomic * $commissionBps, 10_000);

        return Money::fromAtomic(min($share, $submission->platform_fee_atomic), Currency::USD);
    }

    private function sharePayoutAccount(int $referrerId, int $friendId): bool
    {
        return DB::table('payout_accounts as referrer_accounts')
            ->join('payout_accounts as friend_accounts', function ($join): void {
                $join->on('referrer_accounts.method', '=', 'friend_accounts.method')
                    ->on('referrer_accounts.account_hash', '=', 'friend_accounts.account_hash');
            })
            ->where('referrer_accounts.user_id', $referrerId)
            ->where('friend_accounts.user_id', $friendId)
            ->exists();
    }
}
