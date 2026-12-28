<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Notification\Enums\NotificationType;
use App\Domain\Notification\Services\NotificationPreferences;
use App\Domain\Notification\Services\NotificationPresenter;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class NotificationPreferenceController extends Controller
{
    public function __construct(
        private readonly NotificationPreferences $preferences,
        private readonly NotificationPresenter $presenter,
    ) {}

    public function edit(Request $request): Response
    {
        return Inertia::render('settings/notifications', [
            ...$this->presenter->presentSettings($request->user()),
            'status' => $request->session()->get('status'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $rules = ['email' => ['required', 'array']];

        foreach (NotificationType::cases() as $type) {
            $rules['email.'.$type->value] = ['sometimes', 'boolean'];
        }

        $validated = $request->validate($rules);

        $this->preferences->update(
            $request->user(),
            array_map(fn ($value): bool => (bool) $value, $validated['email']),
        );

        return back()->with('status', 'notification-preferences-updated');
    }
}
