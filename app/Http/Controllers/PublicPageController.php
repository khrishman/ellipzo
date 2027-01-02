<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Campaign\Services\CampaignPresenter;
use App\Domain\Campaign\Services\SubmissionService;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Data\PayoutMethod;
use App\Domain\Wallet\Services\PayoutMethodRegistry;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The public Earn and How it works pages. Every number on them comes
 * from the same config the wallet and campaign code use, so the pages
 * can't promise a payout method, hold period or minimum that the site
 * doesn't actually have.
 */
final class PublicPageController extends Controller
{
    public function __construct(private readonly PayoutMethodRegistry $payoutMethods) {}

    public function earn(): Response
    {
        return Inertia::render('public/earn', $this->facts());
    }

    public function howItWorks(): Response
    {
        return Inertia::render('public/how-it-works', $this->facts());
    }

    /** "5.00" -> "5", "7.50" -> "7.5", "10" -> "10". */
    private static function percent(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function facts(): array
    {
        $minimum = Money::fromDecimalString((string) config('payouts.limits.minimum', '1.00'), Currency::USD);

        return [
            'holdDays' => (int) config('campaigns.hold_days', 7),
            'newAccountHoldDays' => (int) config('campaigns.new_account_hold_days', 14),
            'newAccountAgeDays' => (int) config('campaigns.new_account_age_days', 30),
            'reviewDays' => SubmissionService::reviewDays(),
            'minimumWithdrawal' => CampaignPresenter::money($minimum),
            'referralPercent' => (bool) config('referrals.enabled', true) ? self::percent((string) config('referrals.commission_percent', '5')) : null,
            // The minimum shown per method is the higher of the site-wide
            // minimum and the method's own (as WithdrawalService applies it).
            'payoutMethods' => array_values(array_map(fn (PayoutMethod $method): array => [
                'label' => $method->label,
                'kind' => $method->isCrypto() ? 'crypto' : 'wallet',
                'countries' => $method->countries->only,
                'exceptCountries' => $method->countries->except,
                'minimum' => CampaignPresenter::money($method->minimum !== null && $method->minimum->isGreaterThan($minimum) ? $method->minimum : $minimum),
                'fee' => $method->fee->isPositive() ? CampaignPresenter::money($method->fee) : null,
                'feeFreeFrom' => $method->feeFreeFrom !== null ? CampaignPresenter::money($method->feeFreeFrom) : null,
            ], $this->payoutMethods->enabled())),
        ];
    }
}
