<?php

declare(strict_types=1);

namespace App\Http\Controllers\Earn;

use App\Domain\Campaign\Services\CampaignEligibility;
use App\Domain\Offerwall\Contracts\OfferwallProvider;
use App\Domain\Offerwall\Models\OfferwallConversion;
use App\Domain\Offerwall\Services\OfferwallService;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Services\WithdrawalPresenter;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Offers and surveys from outside offerwalls, shown inside Ellipzo, and
 * the worker's recent offer rewards.
 */
final class OfferwallController extends Controller
{
    public function index(Request $request, OfferwallService $offerwalls, CampaignEligibility $eligibility): Response
    {
        $user = $request->user();
        $problem = $eligibility->workerProblem($user);
        $providers = $problem === null ? $offerwalls->readyProviders() : [];

        return Inertia::render('earn/offers', [
            'blockedReason' => $problem?->message() ?? ($providers === [] ? 'Offers and surveys are not available yet. Please check back soon.' : null),
            'offerwalls' => array_values(array_map(fn (OfferwallProvider $p): array => [
                'key' => $p->key(),
                'label' => $p->label(),
                'url' => $p->wallUrl($user),
            ], $providers)),
            'holdDays' => (int) config('offerwalls.hold_days', 14),
            'conversions' => OfferwallConversion::query()
                ->where('user_id', $user->id)
                ->orderByDesc('created_at')
                ->limit(20)
                ->get()
                ->map(fn (OfferwallConversion $c): array => [
                    'id' => $c->id,
                    'offerName' => $c->offer_name,
                    'reward' => WithdrawalPresenter::money(Money::fromAtomic($c->reward_atomic, Currency::USD)),
                    'status' => $c->status->value,
                    'statusLabel' => $c->status->label(),
                    'maturesAt' => $c->matures_at?->toIso8601String(),
                    'createdAt' => $c->created_at?->toIso8601String(),
                ])->all(),
        ]);
    }
}
