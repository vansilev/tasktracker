<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Redirect Domains
    |--------------------------------------------------------------------------
    |
    | OAuth clients may only register redirect URIs on these origins.
    | Localhost is port-agnostic so Claude Code and Cursor desktop can
    | use a loopback callback. Do not use "*": that would let any site
    | receive a user's authorization code.
    |
    */

    'redirect_domains' => [
        'https://claude.ai',
        'https://claude.com',
        'https://www.cursor.com',
        'https://cursor.com',
        'http://localhost',
        'http://127.0.0.1',
    ],

    /*
    |--------------------------------------------------------------------------
    | Allowed Custom Schemes
    |--------------------------------------------------------------------------
    |
    | Older Cursor desktop builds still fall back to this private scheme.
    | The host is restricted in McpOAuthRegisterController.
    |
    */

    'custom_schemes' => [
        'cursor',
    ],

    'authorization_server' => null,

    'tool_search' => [
        'max_tool_calls' => 10,
        'max_output_bytes' => 65_536,
    ],

];
