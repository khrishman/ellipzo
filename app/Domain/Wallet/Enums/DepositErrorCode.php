<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Enums;

/**
 * Safe, static reasons a deposit action was refused. message() is shown to
 * the person who tried the action, so it never carries exception text or
 * anyone else's data.
 */
enum DepositErrorCode: string
{
    case NotEligible = 'not_eligible';
    case CountryNotEnabled = 'country_not_enabled';
    case UnknownMethod = 'unknown_method';
    case InvalidAmount = 'invalid_amount';
    case BelowMinimum = 'below_minimum';
    case AboveMaximum = 'above_maximum';
    case InvalidReference = 'invalid_reference';
    case DuplicateReference = 'duplicate_reference';
    case TooManyOpen = 'too_many_open';
    case InvalidProof = 'invalid_proof';
    case InvalidState = 'invalid_state';
    case NotPermitted = 'not_permitted';
    case SelfProcessing = 'self_processing';
    case ClaimedByAnother = 'claimed_by_another';
    case InvalidReceivedAmount = 'invalid_received_amount';
    case InvalidRate = 'invalid_rate';
    case RateRequired = 'rate_required';
    case CreditTooSmall = 'credit_too_small';
    case InvalidReason = 'invalid_reason';
    case WholeRupeesOnly = 'whole_rupees_only';
    case GatewayUnavailable = 'gateway_unavailable';
    case MethodNotInCountry = 'method_not_in_country';
    case InvalidTransactionHash = 'invalid_transaction_hash';
    case CardPaymentsClosed = 'card_payments_closed';

    public function message(): string
    {
        return match ($this) {
            self::NotEligible => 'Your account is not eligible to add funds yet.',
            self::CountryNotEnabled => 'Adding funds is not available in your country yet.',
            self::UnknownMethod => 'That deposit method is not available.',
            self::InvalidAmount => 'Enter the amount you sent as a number, like 5000 or 5000.50.',
            self::BelowMinimum => 'The amount is below the minimum deposit.',
            self::AboveMaximum => 'The amount is above the maximum for one deposit.',
            self::InvalidReference => 'Enter the transaction ID exactly as your wallet shows it (letters and numbers).',
            self::DuplicateReference => 'This transaction ID has already been used for a deposit.',
            self::TooManyOpen => 'You already have the most deposits waiting for review. Wait for one to be checked first.',
            self::InvalidProof => 'The screenshot must be a JPG, PNG or WebP image.',
            self::InvalidState => 'This deposit can no longer be changed that way.',
            self::NotPermitted => 'You do not have permission to do that.',
            self::SelfProcessing => 'Staff cannot process their own deposit.',
            self::ClaimedByAnother => 'Another staff member is already checking this deposit.',
            self::InvalidReceivedAmount => 'Enter the amount that actually arrived in the wallet, like 5000 or 5000.50.',
            self::InvalidRate => 'Enter the exchange rate as NPR per 1 USD, like 133.50.',
            self::RateRequired => 'No default exchange rate is set. Enter the rate to use.',
            self::CreditTooSmall => 'At this rate the deposit is worth less than 0.01 USD.',
            self::InvalidReason => 'Give a short reason (up to 255 characters) - the advertiser will see it.',
            self::WholeRupeesOnly => 'Online payments take whole rupees, like 5000.',
            self::GatewayUnavailable => 'We couldn\'t open the payment page just now, and nothing was charged. Please try again in a few minutes.',
            self::MethodNotInCountry => 'That deposit method is not offered in your country.',
            self::InvalidTransactionHash => 'Enter the transaction hash (TxID) of your transfer on this network, copied from your wallet or a block explorer.',
            self::CardPaymentsClosed => 'Card payments are closed on your account because of an earlier refund or chargeback. Please use another method, or contact support.',
        };
    }
}
