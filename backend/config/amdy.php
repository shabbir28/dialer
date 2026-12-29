<?php

declare(strict_types=1);

// AMDY.IO answering-machine detection. The API key is a provider secret: it is read from the environment only and never returned by the API.
return [
    'api_key' => env('AMDY_API_KEY'),
    'portal_base' => env('AMDY_PORTAL_BASE', 'https://app.amdy.io'),
    'ws_host' => env('AMDY_WS_HOST', 'api.amdy.io'),
    'ws_port' => (int) env('AMDY_WS_PORT', 2443),
    // The call server's own files, read (never written) to see whether the AMD hook and the event permission are in place.
    'dialplan_file' => env('AMDY_DIALPLAN_FILE', '/etc/asterisk/extensions_dialer.conf'),
    'manager_file' => env('AMDY_MANAGER_FILE', '/etc/asterisk/manager_dialer.conf'),
    'script' => env('AMDY_SCRIPT', '/var/lib/asterisk/agi-bin/amdy-amd.py'),
];
