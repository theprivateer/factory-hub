<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Admin
    |--------------------------------------------------------------------------
    |
    | The person the database seeder makes Hub's admin. They come from the
    | environment so that no real address is kept in the repository. When
    | the email is empty, the seeder skips them.
    |
    | Whoever has the email is also the reporter of an issue a program makes
    | without naming one, so change it here when they change it in Hub.
    |
    */

    'admin' => [
        'name' => env('HUB_ADMIN_NAME'),
        'email' => env('HUB_ADMIN_EMAIL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Heartbeat
    |--------------------------------------------------------------------------
    |
    | An address outside Hub that the scheduler pings each minute, once the
    | database has answered, so that something else notices when the pings
    | stop. When it's empty, nothing is pinged (routes/console.php).
    |
    */

    'heartbeat_url' => env('HUB_HEARTBEAT_URL'),

];
