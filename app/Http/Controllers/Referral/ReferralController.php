<?php

declare(strict_types=1);

namespace App\Http\Controllers\Referral;

use App\Domain\Referral\Services\PendingReferral;
use App\Domain\Referral\Services\ReferralPresenter;
use App\Domain\Referral\Services\ReferralService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class ReferralController extends Controller
{
    public function __construct(
        private readonly ReferralService $referrals,
        private readonly ReferralPresenter $presenter,
        private readonly PendingReferral $pendingReferral,
    ) {}

    /** The signed-in user's invite link and the friends who joined with it. */
    public function index(Request $request): Response
    {
        return Inertia::render('referrals/index', $this->presenter->presentForUser($request->user()));
    }

    /**
     * An invite link. Remembers the code (when it belongs to someone who
     * can still refer people) and sends the visitor to sign up. Someone
     * already signed in just goes to their dashboard.
     */
    public function visit(Request $request, string $code): RedirectResponse
    {
        if ($request->user() !== null) {
            return redirect()->route('dashboard');
        }

        if ($this->referrals->referrerFor($code) !== null) {
            $this->pendingReferral->remember($request, $code);
        }

        return redirect()->route('register');
    }
}
