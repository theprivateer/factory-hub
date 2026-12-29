<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Redirect Domains
    |--------------------------------------------------------------------------
    |
    | Where an MCP client that registers itself may send people back to, with
    | the code that connects it: an app on their own computer, on any port,
    | or Claude's website. Anything else is refused, so that a stranger's
    | site can't ask to connect. The package's own default allows all.
    |
    */

    'redirect_domains' => [
        'http://localhost',
        'http://127.0.0.1',
        'http://[::1]',
        'https://claude.ai',
        'https://claude.com',
    ],

];
