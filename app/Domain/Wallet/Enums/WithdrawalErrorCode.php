<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Enums;

/**
 * Safe, static reasons a withdrawal action was refused. message() is
 * written to be shown to the person who tried the action - never raw
 * balances of other accounts or exception text.
 */
enum WithdrawalErrorCode: string
{
    case NotEligible = 'not_eligible';
    case CountryNotEnabled = 'country_not_enabled';
    case UnknownMethod = 'unknown_method';
    case InvalidDestination = 'invalid_destination';
    case InvalidAmount = 'invalid_amount';
    case InvalidReference = 'invalid_reference';
    case InvalidPayoutAmount = 'invalid_payout_amount';
    case InvalidReason = 'invalid_reason';
    case BelowMinimum = 'below_minimum';
    case AboveMaximum = 'above_maximum';
    case DailyLimitReached = 'daily_limit_reached';
    case MonthlyLimitReached = 'monthly_limit_reached';
    case InsufficientBalance = 'insufficient_balance';
    case OpenWithdrawalExists = 'open_withdrawal_exists';
    case InvalidState = 'invalid_state';
    case NotPermitted = 'not_permitted';
    case SelfProcessing = 'self_processing';
    case ClaimedByAnother = 'claimed_by_another';
    case DuplicateReference = 'duplicate_reference';
    case HeldForReview = 'held_for_review';
    case NotHeldForReview = 'not_held_for_review';
    case MethodNotInCountry = 'method_not_in_country';
    case OwnDepositAddress = 'own_deposit_address';
    case InvalidTransactionHash = 'invalid_transaction_hash';
    case OpenRiskFlags = 'open_risk_flags';

    public function message(): string
    {
        return match ($this) {
            self::NotEligible => 'Your account is not eligible for withdrawals yet.',
            self::CountryNotEnabled => 'Withdrawals are not available in your country yet.',
            self::UnknownMethod => 'That payout method is not available.',
            self::InvalidDestination => 'That payout account does not look right for this method.',
            self::InvalidAmount => 'Enter the amount as a number, like 25 or 25.50.',
            self::InvalidReference => 'Enter the provider transaction reference (up to 100 characters).',
            self::InvalidPayoutAmount => 'Enter the amount you actually sent, like 3300 or 3300.50.',
            self::InvalidReason => 'Give a short reason (up to 255 characters) - the user will see it.',
            self::BelowMinimum => 'The amount is below the minimum withdrawal.',
            self::AboveMaximum => 'The amount is above the maximum for one withdrawal.',
            self::DailyLimitReached => 'This would go over your daily withdrawal limit.',
            self::MonthlyLimitReached => 'This would go over your 30-day withdrawal limit.',
            self::InsufficientBalance => 'You do not have enough available balance for this withdrawal.',
            self::OpenWithdrawalExists => 'You already have a withdrawal in progress.',
            self::InvalidState => 'This withdrawal can no longer be changed that way.',
            self::NotPermitted => 'You do not have permission to do that.',
            self::SelfProcessing => 'Staff cannot process their own withdrawal.',
            self::ClaimedByAnother => 'Another staff member is already handling this withdrawal.',
            self::DuplicateReference => 'That transaction reference is already recorded for this payout method.',
            self::HeldForReview => 'This withdrawal is held for review. Clear the hold or reject it before paying.',
            self::NotHeldForReview => 'This withdrawal is not held for review.',
            self::MethodNotInCountry => 'That payout method is not offered in your country.',
            self::OwnDepositAddress => 'That is one of Ellipzo\'s own deposit addresses. Enter your own wallet address.',
            self::InvalidTransactionHash => 'Enter the transaction hash of the transfer you sent on this network.',
            self::OpenRiskFlags => 'This account has fraud flags waiting for review. Clear or confirm them on the Risk page first.',
        };
    }
}
