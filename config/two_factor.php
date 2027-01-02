<?php

declare(strict_types=1);

return [

    // When true, anyone with a staff role must turn on two-step login
    // (Settings > Security) before the admin area opens for them.
    'required_for_staff' => (bool) env('TWO_FACTOR_REQUIRED_FOR_STAFF', false),

    // Shown in the authenticator app next to the account.
    'issuer' => env('TWO_FACTOR_ISSUER', env('APP_NAME', 'Ellipzo')),

    // How many one-time recovery codes a user gets.
    'recovery_codes' => 8,

    // How long the "enter your code" step waits after the password was
    // accepted, in minutes.
    'challenge_minutes' => 10,

];
