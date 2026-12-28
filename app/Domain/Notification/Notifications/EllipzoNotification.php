<?php

declare(strict_types=1);

namespace App\Domain\Notification\Notifications;

use App\Domain\Notification\Enums\NotificationType;
use App\Domain\Notification\Services\NotificationPreferences;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * One notice to one user. The in-app copy is written straight away (the
 * database channel runs on the sync connection); the email copy, when
 * the user wants it, goes on the queue, so a slow or broken mail server
 * never holds up or breaks the request that caused it.
 *
 * $detail is free text someone else wrote (a refusal reason, a staff
 * note). It is shown in the app only, never put in an email, so nobody
 * can use Ellipzo's mail to send links or text of their own.
 */
final class EllipzoNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string  $url  A path inside Ellipzo, starting with one "/".
     * @param  array<string, int|string|null>  $meta  Extra ids kept with the in-app copy.
     */
    public function __construct(
        public readonly NotificationType $kind,
        public readonly string $title,
        public readonly string $body,
        public readonly string $url,
        public readonly ?string $detail = null,
        public readonly ?string $mailHint = null,
        public readonly array $meta = [],
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        if ($notifiable instanceof User && app(NotificationPreferences::class)->wantsEmail($notifiable, $this->kind)) {
            return ['database', 'mail'];
        }

        return ['database'];
    }

    /**
     * @return array<string, string>
     */
    public function viaConnections(): array
    {
        return ['database' => 'sync'];
    }

    public function databaseType(object $notifiable): string
    {
        return $this->kind->value;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'body' => $this->body,
            'detail' => $this->detail,
            'url' => $this->url,
            ...$this->meta,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = $notifiable instanceof User ? trim((string) $notifiable->name) : '';

        $message = (new MailMessage)
            ->subject(self::oneLine($this->title))
            ->greeting($name !== '' ? 'Hi '.self::plain($name).',' : 'Hi,')
            ->line(self::plain($this->body));

        if ($this->mailHint !== null) {
            $message->line(self::plain($this->mailHint));
        }

        return $message
            ->action('Open Ellipzo', url($this->url))
            ->line('You can choose which emails you get on your notification settings page: '.url('/settings/notifications'));
    }

    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text));
    }

    /**
     * Mail lines are rendered as Markdown, so text that came from users
     * (a campaign title, a name) could turn into a link or heading. Every
     * Markdown character is escaped so it shows as typed.
     */
    private static function plain(string $text): string
    {
        return (string) preg_replace('/([\\\\`*_{}\[\]()#+\-.!|~<>])/', '\\\\$1', self::oneLine($text));
    }
}
