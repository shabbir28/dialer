<?php

declare(strict_types=1);

$testing = env('APP_ENV', 'local') === 'testing';
$redis = [
    'scheme' => 'tcp',
    'url' => env('REDIS_URL'),
    'host' => env('REDIS_HOST', '127.0.0.1'),
    'port' => env('REDIS_PORT', 6379),
    'username' => env('REDIS_USERNAME'),
    'password' => env('REDIS_PASSWORD'),
    'timeout' => 2.0,
    'read_write_timeout' => 2.0,
];

return [
    'default' => env('DB_CONNECTION', 'pgsql'),
    'connections' => [
        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', 55432),
            'database' => env('DB_DATABASE', $testing ? 'dialer_test' : 'dialer_dev'),
            'username' => env('DB_USERNAME', 'dialer_app'),
            'password' => env('DB_PASSWORD'),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'timezone' => 'UTC',
            'sslmode' => 'prefer',
            'mask_bindings_in_exception_messages' => true,
            'options' => [PDO::ATTR_TIMEOUT => 2],
        ],
    ],
    'migrations' => ['table' => 'migrations', 'update_date_on_publish' => true],
    'redis' => [
        'client' => env('REDIS_CLIENT', 'predis'),
        'options' => ['prefix' => $testing ? 'dialer_test:' : 'dialer_dev:'],
        'default' => [...$redis, 'database' => $testing ? 2 : 0],
        'cache' => [...$redis, 'database' => $testing ? 3 : 1],
    ],
];
