<?php

/*
|--------------------------------------------------------------------------
| Support tickets
|--------------------------------------------------------------------------
|
| Users raise a problem from the Support page, optionally linked to one of
| their own submissions, withdrawals, deposits or campaigns. Staff with
| support.view see the queue; support.respond lets them assign, reply,
| add internal notes and close.
|
| All limits are placeholders until finalised.
|
*/

return [
    // Tickets one user can have open (waiting for staff or for them) at
    // the same time, and new tickets one user can open in 24 hours.
    'max_open_per_user' => (int) env('SUPPORT_MAX_OPEN_PER_USER', 5),
    'max_new_per_day' => (int) env('SUPPORT_MAX_NEW_PER_DAY', 10),

    // Longest message, in characters.
    'max_message_length' => (int) env('SUPPORT_MAX_MESSAGE_LENGTH', 5000),

    // A user can reply to a closed ticket (which opens it again) for this
    // many days after it was closed. After that they open a new one.
    'reopen_days' => (int) env('SUPPORT_REOPEN_DAYS', 7),

    // Optional screenshot on a message. Stored on a private disk and only
    // served through routes that check who is asking.
    'attachments' => [
        'disk' => env('SUPPORT_ATTACHMENT_DISK', 'local'),
        'max_kilobytes' => (int) env('SUPPORT_ATTACHMENT_MAX_KB', 5120),
    ],
];
