<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Redirect Domains
    |--------------------------------------------------------------------------
    |
    | Where an MCP client that registers itself may send people back to, with
    | the code that connects it. The first three are for an app on their own
    | computer, on any port and path. Anywhere else has to be exactly what's
    | here, as RegisterClientController checks: not only the same domain.
    | The last is Claude's website. The package's own default allows all.
    |
    */

    'redirect_domains' => [
        'http://localhost',
        'http://127.0.0.1',
        'http://[::1]',
        'https://claude.ai/api/mcp/auth_callback',
    ],

];
