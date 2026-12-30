<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Local Development Conveniences
    |--------------------------------------------------------------------------
    |
    | Only read by seeders that refuse to run outside the local/testing
    | environments (see database/seeders/LocalCountrySeeder.php).
    |
    | enabled_countries: comma-separated country codes to open for every
    | feature when you run `php artisan db:seed` on a local database, so a
    | fresh install isn't closed everywhere. Example: "NP,IN".
    |
    */

    'enabled_countries' => env('LOCAL_ENABLED_COUNTRIES', ''),

];
