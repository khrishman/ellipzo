<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Admin\Services\AdminUserPresenter;
use App\Domain\Shared\Exceptions\MoneyExceptionInterface;
use App\Domain\Shared\Money\Currency;
use App\Domain\Shared\Money\Money;
use App\Domain\Wallet\Data\SubmitAdministrativeAdjustmentCommand;
use App\Domain\Wallet\Enums\AdministrativeAdjustmentDirection;
use App\Domain\Wallet\Enums\WalletAccountType;
use App\Domain\Wallet\Exceptions\InsufficientBalanceException;
use App\Domain\Wallet\Exceptions\LedgerPostingExceptionInterface;
use App\Domain\Wallet\Exceptions\SelfAdjustmentNotPermittedException;
use App\Domain\Wallet\Services\AdministrativeAdjustmentService;
use App\Domain\Wallet\Services\WalletAccountProvisioner;
use App\Enums\AccountStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdjustBalanceRequest;
use App\Http\Requests\Admin\UpdateAccountStatusRequest;
use App\Models\User;
use App\Support\AccountStatusTransitioner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Staff user management. Viewing needs users.view; changing an account
 * status needs users.status.manage and goes only through
 * AccountStatusTransitioner; adjusting a balance needs ledger.adjust and
 * goes only through AdministrativeAdjustmentService, which posts a
 * balanced double-entry transaction against platform suspense and
 * writes its own audit event. Nothing here writes a balance or a status
 * directly.
 */
final class UserManagementController extends Controller
{
    private const int PER_PAGE = 25;

    public function __construct(
        private readonly AdminUserPresenter $presenter,
    ) {}

    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('q', ''));
        $search = mb_substr($search, 0, 100);
        $status = $request->query('status');
        $status = is_string($status) && AccountStatus::tryFrom($status) !== null ? $status : '';
        $country = strtoupper(trim((string) $request->query('country', '')));
        $country = preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : '';
        $staffOnly = $request->boolean('staff');

        $query = User::query()->with(['profile:user_id,username,country_code', 'roles:id,name']);

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function ($q) use ($search, $like): void {
                if (ctype_digit($search)) {
                    $q->orWhere('id', (int) $search);
                }

                $q->orWhere('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('referral_code', $search)
                    ->orWhereHas('profile', fn ($p) => $p->where('username_normalized', 'like', '%'.mb_strtolower($search).'%'));
            });
        }

        if ($status !== '') {
            $query->where('account_status', $status);
        }

        if ($country !== '') {
            $query->whereHas('profile', fn ($p) => $p->where('country_code', $country));
        }

        if ($staffOnly) {
            $query->whereHas('roles');
        }

        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('admin/users/index', [
            'users' => $page->getCollection()->map(fn (User $user): array => AdminUserPresenter::summary($user))->values()->all(),
            'pagination' => [
                'currentPage' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
                'total' => $page->total(),
                'previousUrl' => $page->previousPageUrl(),
                'nextUrl' => $page->nextPageUrl(),
            ],
            'filters' => ['q' => $search, 'status' => $status, 'country' => $country, 'staff' => $staffOnly],
            'statusOptions' => array_map(fn (AccountStatus $s): array => [
                'value' => $s->value,
                'label' => AdminUserPresenter::statusLabel($s),
            ], AccountStatus::cases()),
        ]);
    }

    public function show(Request $request, User $user): Response
    {
        return Inertia::render('admin/users/show', $this->presenter->detail($user, $request->user()));
    }

    public function updateStatus(UpdateAccountStatusRequest $request, User $user, AccountStatusTransitioner $transitioner): RedirectResponse
    {
        $transitioner->transition(
            $request->user(),
            $user,
            AccountStatus::from($request->validated('status')),
            $request->validated('reason'),
        );

        return back()->with('status', 'account-status-updated');
    }

    public function adjustBalance(
        AdjustBalanceRequest $request,
        User $user,
        AdministrativeAdjustmentService $adjustments,
        WalletAccountProvisioner $provisioner,
    ): RedirectResponse {
        $actor = $request->user();

        if ($user->is($actor)) {
            return back()->withErrors(['adjustment' => 'You cannot adjust your own balance.']);
        }

        // Accounts are created lazily elsewhere in the app; make sure the
        // target exists (empty, no money moved) before adjusting it.
        $provisioner->provisionUserAccounts($user);

        try {
            $adjustments->submit(new SubmitAdministrativeAdjustmentCommand(
                actor: $actor,
                targetUser: $user,
                targetAccountType: WalletAccountType::from($request->validated('account')),
                direction: AdministrativeAdjustmentDirection::from($request->validated('direction')),
                amount: Money::fromDecimalString($request->validated('amount'), Currency::USD),
                internalReason: $request->validated('reason'),
                userVisibleDescription: $request->validated('description') ?: null,
                idempotencyKey: 'staff-'.strtolower($request->validated('idempotency_key')),
                correlationId: (string) Str::uuid(),
            ));
        } catch (InsufficientBalanceException) {
            return back()->withErrors(['amount' => 'That would take the balance below zero.']);
        } catch (SelfAdjustmentNotPermittedException) {
            return back()->withErrors(['adjustment' => 'You cannot adjust your own balance.']);
        } catch (LedgerPostingExceptionInterface|MoneyExceptionInterface $exception) {
            // The whole posting rolled back; keep the cause in the logs.
            report($exception);

            return back()->withErrors(['adjustment' => 'The adjustment could not be posted. Nothing was changed.']);
        }

        return back()->with('status', 'balance-adjusted');
    }
}
