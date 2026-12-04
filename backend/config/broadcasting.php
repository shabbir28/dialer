<?php

declare(strict_types=1);

return [
    'default' => 'null',
    'connections' => [
        'null' => ['driver' => 'null'],
        'reverb' => [
            'driver' => 'reverb',
            'key' => env('REVERB_APP_KEY'),
            'secret' => env('REVERB_APP_SECRET'),
            'app_id' => env('REVERB_APP_ID'),
            'options' => ['host' => '127.0.0.1', 'port' => (int) env('REVERB_PORT', 8080), 'scheme' => 'http', 'useTLS' => false],
            'client_options' => ['connect_timeout' => 1, 'timeout' => 2, 'allow_redirects' => false, 'proxy' => ''],
        ],
    ],
];
