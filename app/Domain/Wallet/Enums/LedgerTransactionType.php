<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Enums;

/**
 * The approved transaction-type vocabulary (Task 2.1, plus
 * earning_maturity for campaigns: earning_pending -> earning_available
 * once a task reward's hold period ends, and referral_commission: Ellipzo's
 * platform_fee -> a referrer's earning_available when a referred friend's
 * task reward matures, deposit_return: advertising_available -> a deposit
 * provider's clearing account when a card payment is refunded or charged
 * back, deposit_return_restore: the way back when the provider returns
 * that money (a chargeback Ellipzo won), offerwall_credit: an offerwall
 * provider's clearing account -> a worker's earning_pending (and
 * Ellipzo's share -> platform_fee) when the provider confirms an offer,
 * offerwall_reversal: the way back when the provider reverses it). Domain-neutral
 * fund_reservation/fund_release replace the superseded campaign-specific
 * names; reversal and administrative_adjustment are kept distinct, never
 * merged. Schema capability only in Task 2.3 - nothing in this task writes
 * a row of any of these types.
 */
enum LedgerTransactionType: string
{
    case FundReservation = 'fund_reservation';
    case FundRelease = 'fund_release';
    case SubmissionSettlement = 'submission_settlement';
    case EarningMaturity = 'earning_maturity';
    case ReferralCommission = 'referral_commission';
    case DepositCredit = 'deposit_credit';
    case DepositReturn = 'deposit_return';
    case DepositReturnRestore = 'deposit_return_restore';
    case OfferwallCredit = 'offerwall_credit';
    case OfferwallReversal = 'offerwall_reversal';
    case WithdrawalHold = 'withdrawal_hold';
    case WithdrawalSettlement = 'withdrawal_settlement';
    case WithdrawalRelease = 'withdrawal_release';
    case Reversal = 'reversal';
    case AdministrativeAdjustment = 'administrative_adjustment';
}
