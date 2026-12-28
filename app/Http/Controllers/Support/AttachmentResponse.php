<?php

declare(strict_types=1);

namespace App\Http\Controllers\Support;

use App\Domain\Support\Models\SupportMessage;
use App\Domain\Support\Models\SupportTicket;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams a message's screenshot from the private disk. Only the three
 * image types SupportService accepts are ever stored, and the response
 * forbids content sniffing and running anything.
 */
final class AttachmentResponse
{
    public static function for(SupportTicket $ticket, SupportMessage $message, string $disk): StreamedResponse
    {
        abort_unless($message->ticket_id === $ticket->id, 404);

        $storage = Storage::disk($disk);

        abort_if($message->attachment_path === null || ! $storage->exists($message->attachment_path), 404);

        return $storage->response(
            $message->attachment_path,
            'support-'.$ticket->reference().'-'.strtolower(substr($message->id, -6)).'.'.pathinfo($message->attachment_path, PATHINFO_EXTENSION),
            [
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
                'Content-Security-Policy' => "default-src 'none'",
            ],
        );
    }
}
