<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Campaign\Services\PlatformFeePolicy;
use App\Domain\Referral\Services\ReferralPolicy;
use App\Domain\Wallet\Data\DepositMethod;
use App\Domain\Wallet\Data\PayoutMethod;
use App\Domain\Wallet\Services\DepositMethodRegistry;
use App\Domain\Wallet\Services\PayoutMethodRegistry;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateCountryCapabilityRequest;
use App\Models\AuditEvent;
use App\Models\Country;
use App\Models\CountryCapability;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Platform settings in one place, all behind settings.manage.
 *
 * Country settings (what each country may do) are edited here; every
 * change is written together with an audit event in one transaction.
 * Everything else on the page - fees, holds, limits, payment methods -
 * comes from config/.env and is shown read-only with the setting name to
 * change, because those values are read at boot (config:cache) and
 * changing them safely needs a deploy, not a form.
 */
final class PlatformSettingsController extends Controller
{
    private const array FLAGS = [
        'registration_enabled',
        'earning_enabled',
        'advertising_enabled',
        'deposits_enabled',
        'withdrawals_enabled',
    ];

    public function __construct(
        private readonly PlatformFeePolicy $fees,
        private readonly ReferralPolicy $referrals,
        private readonly PayoutMethodRegistry $payoutMethods,
        private readonly DepositMethodRegistry $depositMethods,
    ) {}

    public function show(): Response
    {
        $countries = Country::query()
            ->with('capability')
            ->orderBy('name')
            ->get()
            ->map(fn (Country $country): array => [
                'code' => $country->code,
                'name' => $country->name,
                'registrationEnabled' => (bool) $country->capability?->registration_enabled,
                'earningEnabled' => (bool) $country->capability?->earning_enabled,
                'advertisingEnabled' => (bool) $country->capability?->advertising_enabled,
                'depositsEnabled' => (bool) $country->capability?->deposits_enabled,
                'withdrawalsEnabled' => (bool) $country->capability?->withdrawals_enabled,
                'minimumAge' => $country->capability?->minimum_age ?? 18,
                'notes' => $country->capability?->notes,
            ])
            ->values()
            ->all();

        $fee = $this->fees->current();

        return Inertia::render('admin/settings/index', [
            'countries' => $countries,
            'config' => [
                'campaigns' => [
                    ['label' => 'Platform fee', 'value' => $fee->percent().'% ('.($fee->mode->value === 'on_top' ? 'added on top of the budget' : 'taken from the reward').')', 'env' => 'CAMPAIGN_PLATFORM_FEE_PERCENT, CAMPAIGN_PLATFORM_FEE_MODE'],
                    ['label' => 'Reward hold', 'value' => config('campaigns.hold_days').' days ('.config('campaigns.new_account_hold_days').' for accounts under '.config('campaigns.new_account_age_days').' days old)', 'env' => 'CAMPAIGN_HOLD_DAYS, CAMPAIGN_NEW_ACCOUNT_HOLD_DAYS, CAMPAIGN_NEW_ACCOUNT_AGE_DAYS'],
                    ['label' => 'Reward per task', 'value' => '$'.config('campaigns.min_reward').' to $'.config('campaigns.max_reward'), 'env' => 'CAMPAIGN_MIN_REWARD, CAMPAIGN_MAX_REWARD'],
                    ['label' => 'Most tasks per campaign', 'value' => (string) config('campaigns.max_slots'), 'env' => 'CAMPAIGN_MAX_SLOTS'],
                ],
                'payouts' => [
                    ['label' => 'Minimum payout', 'value' => '$'.config('payouts.limits.minimum'), 'env' => 'PAYOUT_MINIMUM_USD'],
                    ['label' => 'Most per request', 'value' => '$'.config('payouts.limits.maximum_per_request'), 'env' => 'PAYOUT_MAXIMUM_USD'],
                    ['label' => 'Daily limit', 'value' => '$'.config('payouts.limits.daily'), 'env' => 'PAYOUT_DAILY_LIMIT_USD'],
                    ['label' => '30-day limit', 'value' => '$'.config('payouts.limits.rolling_30_days'), 'env' => 'PAYOUT_30_DAY_LIMIT_USD'],
                ],
                'referrals' => [
                    ['label' => 'Referral program', 'value' => $this->referrals->enabled() ? 'On' : 'Off', 'env' => 'REFERRAL_ENABLED'],
                    ['label' => 'Referrer share', 'value' => ReferralPolicy::percentLabel($this->referrals->commissionBasisPoints()).'% for '.$this->referrals->commissionDays().' days', 'env' => 'REFERRAL_COMMISSION_PERCENT, REFERRAL_COMMISSION_DAYS'],
                    ['label' => 'Sign-ups per code per day', 'value' => (string) $this->referrals->dailySignupLimit(), 'env' => 'REFERRAL_DAILY_SIGNUP_LIMIT'],
                ],
            ],
            'payoutMethods' => array_values(array_map(fn (PayoutMethod $m): array => [
                'key' => $m->key,
                'label' => $m->label,
                'enabled' => $m->enabled,
                'countries' => self::countryRuleLabel($m->countries->only, $m->countries->except),
            ], $this->payoutMethods->all())),
            'depositMethods' => array_values(array_map(fn (DepositMethod $m): array => [
                'key' => $m->key,
                'label' => $m->label,
                'enabled' => $m->enabled,
                'manualReady' => $m->acceptsManual(),
                'onlineReady' => $this->depositMethods->acceptsOnline($m),
                'countries' => self::countryRuleLabel($m->countries->only, $m->countries->except),
            ], $this->depositMethods->all())),
        ]);
    }

    public function updateCountry(UpdateCountryCapabilityRequest $request, Country $country): RedirectResponse
    {
        $actor = $request->user();
        $validated = $request->validated();

        DB::transaction(function () use ($actor, $country, $validated): void {
            $capability = CountryCapability::query()->whereKey($country->code)->lockForUpdate()->first();
            $before = $capability ? $this->state($capability) : null;

            $capability ??= new CountryCapability(['country_code' => $country->code]);
            $capability->fill([
                ...array_combine(self::FLAGS, array_map(fn (string $flag): bool => (bool) $validated[$flag], self::FLAGS)),
                'minimum_age' => (int) $validated['minimum_age'],
                'notes' => isset($validated['notes']) && trim((string) $validated['notes']) !== '' ? trim((string) $validated['notes']) : null,
            ]);

            $after = $this->state($capability);

            if ($before === $after) {
                return;
            }

            $capability->save();

            AuditEvent::record(
                actor: $actor,
                action: 'country.capabilities_changed',
                entityType: 'country',
                entityId: null,
                before: ['country' => $country->code, ...($before ?? [])],
                after: ['country' => $country->code, ...$after],
                reason: trim((string) $validated['reason']),
                // audit_events is unique on (entity_type, entity_key,
                // action), so each change gets its own key; the code
                // stays first so it can still be read back.
                entityKey: $country->code.':'.Str::ulid(),
            );
        });

        return back()->with('status', 'country-settings-updated');
    }

    /**
     * @return array<string, bool|int|string|null>
     */
    private function state(CountryCapability $capability): array
    {
        return [
            'registration_enabled' => (bool) $capability->registration_enabled,
            'earning_enabled' => (bool) $capability->earning_enabled,
            'advertising_enabled' => (bool) $capability->advertising_enabled,
            'deposits_enabled' => (bool) $capability->deposits_enabled,
            'withdrawals_enabled' => (bool) $capability->withdrawals_enabled,
            'minimum_age' => (int) $capability->minimum_age,
            'notes' => $capability->notes,
        ];
    }

    /**
     * @param  list<string>  $only
     * @param  list<string>  $except
     */
    private static function countryRuleLabel(array $only, array $except): string
    {
        $label = $only === [] ? 'All countries' : implode(', ', $only);

        return $except === [] ? $label : $label.' except '.implode(', ', $except);
    }
}
