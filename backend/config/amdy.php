<?php

declare(strict_types=1);

// AMDY.IO answering-machine detection. The API key is a provider secret: it is read from the environment only and never returned by the API.
return [
    'api_key' => env('AMDY_API_KEY'),
    'portal_base' => env('AMDY_PORTAL_BASE', 'https://app.amdy.io'),
    'ws_host' => env('AMDY_WS_HOST', 'api.amdy.io'),
    'ws_port' => (int) env('AMDY_WS_PORT', 2443),
    'script' => env('AMDY_SCRIPT', '/var/lib/asterisk/agi-bin/amdy-amd.py'),
];
