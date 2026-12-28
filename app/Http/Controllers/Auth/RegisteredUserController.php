<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domain\Referral\Services\PendingReferral;
use App\Domain\Referral\Services\ReferralService;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterUserRequest;
use App\Models\User;
use App\Models\UserConsent;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;

class RegisteredUserController extends Controller
{
    public function __construct(
        private readonly WalletAccountProvisioner $walletAccountProvisioner,
        private readonly ReferralService $referrals,
        private readonly PendingReferral $pendingReferral,
    ) {}

    /**
     * Display the registration page. A ?ref= invite code is remembered
     * the same way an /r/{code} link is, and the page names who invited
     * the visitor.
     */
    public function create(Request $request): Response
    {
        if ($request->filled('ref') && $this->referrals->referrerFor($request->query('ref')) !== null) {
            $this->pendingReferral->remember($request, (string) $request->query('ref'));
        }

        $referrer = $this->referrals->referrerFor($this->pendingReferral->code($request));

        return Inertia::render('auth/register', [
            'invitedBy' => $referrer !== null ? self::firstName($referrer->name) : null,
        ]);
    }

    /**
     * Handle an incoming registration request.
     *
     * The user row, both required consent records, the four
     * user-scoped wallet accounts and the referral row (when the visitor
     * came through a valid invite) are created inside one transaction:
     * either all of them exist or none of them do. The Registered event
     * and login only happen after that transaction has actually
     * committed, so a consent or provisioning failure can never leave
     * behind an unconsented, unprovisioned, already-authenticated
     * account.
     */
    public function store(RegisterUserRequest $request): RedirectResponse
    {
        $referralCode = $this->pendingReferral->code($request);

        $user = DB::transaction(function () use ($request, $referralCode) {
            $user = User::create([
                'name' => $request->validated('name'),
                'email' => $request->validated('email'),
                'password' => Hash::make($request->validated('password')),
            ]);

            UserConsent::recordAcceptance($user, 'terms', 'registration_checkbox');
            UserConsent::recordAcceptance($user, 'privacy', 'registration_checkbox');

            $this->walletAccountProvisioner->provisionUserAccountsWithinTransaction($user);

            $this->referrals->attachWithinTransaction($user, $referralCode);

            return $user;
        });

        $this->pendingReferral->forget($request);

        event(new Registered($user));

        Auth::login($user);

        $request->session()->regenerate();

        return redirect()->route('dashboard');
    }

    private static function firstName(string $name): string
    {
        $first = strtok(trim($name), ' ');

        return $first === false ? trim($name) : $first;
    }
}
