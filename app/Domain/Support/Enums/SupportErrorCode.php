<?php

declare(strict_types=1);

namespace App\Domain\Support\Enums;

/**
 * Safe, static reasons a support action was refused. message() is shown
 * to the person who tried the action, so it never carries exception text
 * or anyone else's data.
 */
enum SupportErrorCode: string
{
    case InvalidCategory = 'invalid_category';
    case InvalidSubject = 'invalid_subject';
    case InvalidMessage = 'invalid_message';
    case UnknownItem = 'unknown_item';
    case TooManyOpen = 'too_many_open';
    case TooManyToday = 'too_many_today';
    case InvalidAttachment = 'invalid_attachment';
    case Closed = 'closed';
    case InvalidState = 'invalid_state';
    case NotPermitted = 'not_permitted';
    case OwnTicket = 'own_ticket';

    public function message(): string
    {
        return match ($this) {
            self::InvalidCategory => 'Choose what your request is about.',
            self::InvalidSubject => 'Give your request a short subject (up to 120 characters).',
            self::InvalidMessage => 'Write a message of up to '.self::maxLength().' characters.',
            self::UnknownItem => 'Choose one of your own items from the list, or leave it empty.',
            self::TooManyOpen => 'You already have the most open requests. Reply to one of them, or close one you no longer need.',
            self::TooManyToday => 'You have opened the most requests for today. Please reply to an existing one or try again tomorrow.',
            self::InvalidAttachment => 'The screenshot must be a JPG, PNG or WebP image.',
            self::Closed => 'This request is closed. Please open a new one.',
            self::InvalidState => 'This request can no longer be changed that way.',
            self::NotPermitted => 'You do not have permission to do that.',
            self::OwnTicket => 'Staff cannot handle their own support request.',
        };
    }

    private static function maxLength(): int
    {
        return max(1, (int) config('support.max_message_length', 5000));
    }
}
