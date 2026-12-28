<?php

declare(strict_types=1);

namespace App\Domain\Notification\Services;

use App\Domain\Notification\Enums\NotificationType;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;

final class NotificationPresenter
{
    public const int PER_PAGE = 20;

    public function __construct(private readonly NotificationPreferences $preferences) {}

    /**
     * @return array<string, mixed>
     */
    public function presentList(User $user): array
    {
        $page = $user->notifications()->latest()->paginate(self::PER_PAGE)->withQueryString();

        return [
            // Not "notifications": that name is the shared unread count.
            'items' => collect($page->items())->map(fn (DatabaseNotification $n): array => $this->item($n))->all(),
            'pagination' => [
                'currentPage' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
                'total' => $page->total(),
                'previousPageUrl' => $page->previousPageUrl(),
                'nextPageUrl' => $page->nextPageUrl(),
            ],
            'unreadCount' => $user->unreadNotifications()->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function presentSettings(User $user): array
    {
        $choices = $this->preferences->emailChoicesFor($user);
        $groups = [];

        foreach ($this->preferences->typesFor($user) as $type) {
            $groups[$type->group()][] = [
                'type' => $type->value,
                'label' => $type->label(),
                'email' => $choices[$type->value],
                'emailByDefault' => $type->emailByDefault(),
            ];
        }

        return [
            'groups' => array_map(
                fn (string $label, array $types): array => ['label' => $label, 'types' => $types],
                array_keys($groups),
                array_values($groups),
            ),
            'canEmail' => $user->email_verified_at !== null,
        ];
    }

    /**
     * Only a path inside Ellipzo is ever returned, so a stored notice can
     * never send someone to another site.
     */
    public static function safeUrl(mixed $url): string
    {
        if (! is_string($url) || preg_match('#^/(?![/\\\\])[^\s]*$#', $url) !== 1) {
            return '/notifications';
        }

        return $url;
    }

    /**
     * @return array<string, mixed>
     */
    private function item(DatabaseNotification $notification): array
    {
        $data = is_array($notification->data) ? $notification->data : [];
        $type = NotificationType::tryFrom($notification->type);

        return [
            'id' => $notification->id,
            'type' => $notification->type,
            'group' => $type?->group(),
            'title' => (string) ($data['title'] ?? $type?->label() ?? 'Notice'),
            'body' => (string) ($data['body'] ?? ''),
            'detail' => isset($data['detail']) && is_string($data['detail']) ? $data['detail'] : null,
            'url' => self::safeUrl($data['url'] ?? null),
            'readAt' => $notification->read_at?->toIso8601String(),
            'createdAt' => $notification->created_at?->toIso8601String(),
        ];
    }
}
