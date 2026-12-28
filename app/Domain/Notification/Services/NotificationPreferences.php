<?php

declare(strict_types=1);

namespace App\Domain\Notification\Services;

use App\Domain\Notification\Enums\NotificationType;
use App\Domain\Notification\Models\NotificationPreference;
use App\Enums\AccountStatus;
use App\Models\User;

/**
 * Which notices a user gets by email. In-app notices are always on: they
 * are the record of what happened, and they never leave the site.
 */
final class NotificationPreferences
{
    public function wantsEmail(User $user, NotificationType $type): bool
    {
        // Only mail an address the user has proved they own, and never a
        // closed account.
        if ($user->email === null || $user->email === '' || $user->email_verified_at === null) {
            return false;
        }

        if ($user->account_status === AccountStatus::Closed) {
            return false;
        }

        $choice = NotificationPreference::query()
            ->where('user_id', $user->id)
            ->where('type', $type->value)
            ->value('email');

        return $choice === null ? $type->emailByDefault() : (bool) $choice;
    }

    /**
     * The types this user can receive. Staff queue alerts only show for
     * staff who can act on that queue.
     *
     * @return list<NotificationType>
     */
    public function typesFor(User $user): array
    {
        return array_values(array_filter(
            NotificationType::cases(),
            fn (NotificationType $type): bool => $type->staffPermission() === null || $user->can($type->staffPermission()),
        ));
    }

    /**
     * @return array<string, bool> type value => email on
     */
    public function emailChoicesFor(User $user): array
    {
        $saved = NotificationPreference::query()
            ->where('user_id', $user->id)
            ->pluck('email', 'type')
            ->all();

        $choices = [];

        foreach ($this->typesFor($user) as $type) {
            $choices[$type->value] = array_key_exists($type->value, $saved) ? (bool) $saved[$type->value] : $type->emailByDefault();
        }

        return $choices;
    }

    /**
     * Saves the given email choices. Types the user can't receive, and
     * unknown keys, are ignored.
     *
     * @param  array<string, bool>  $choices
     */
    public function update(User $user, array $choices): void
    {
        foreach ($this->typesFor($user) as $type) {
            if (! array_key_exists($type->value, $choices)) {
                continue;
            }

            NotificationPreference::query()->updateOrCreate(
                ['user_id' => $user->id, 'type' => $type->value],
                ['email' => (bool) $choices[$type->value]],
            );
        }
    }
}
