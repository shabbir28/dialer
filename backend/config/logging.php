<?php

declare(strict_types=1);

use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\StreamHandler;

return [
    'default' => 'foundation',
    'channels' => [
        'foundation' => [
            'driver' => 'monolog',
            'handler' => StreamHandler::class,
            'with' => ['stream' => 'php://stderr'],
            'formatter' => JsonFormatter::class,
            'level' => 'info',
        ],
        'emergency' => ['path' => storage_path('logs/laravel.log')],
    ],
];
