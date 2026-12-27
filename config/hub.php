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
    */

    'admin' => [
        'name' => env('HUB_ADMIN_NAME'),
        'email' => env('HUB_ADMIN_EMAIL'),
    ],

];
