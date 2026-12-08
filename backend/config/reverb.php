<?php

declare(strict_types=1);

// Retain the installed server's rate limits, keepalive settings and connection defaults.
$settings = require dirname(__DIR__).'/vendor/laravel/reverb/config/reverb.php';
$port = (int) env('REVERB_PORT', 8080);
$settings['servers']['reverb']['host'] = '127.0.0.1';
$settings['servers']['reverb']['hostname'] = '127.0.0.1';
$settings['servers']['reverb']['port'] = $port;
$settings['servers']['reverb']['scaling']['enabled'] = false;
$settings['apps']['apps'][0]['options'] = ['host' => '127.0.0.1', 'port' => $port, 'scheme' => 'http', 'useTLS' => false];
$settings['apps']['apps'][0]['allowed_origins'] = ['127.0.0.1', 'localhost', '[::1]'];
foreach (explode(',', (string) env('DIALER_PUBLIC_DEMO_ORIGIN', '')) as $demoOrigin) {
    $demoAddress = parse_url($demoOrigin);
    $demoHost = $demoAddress['host'] ?? null;
    $demoPort = isset($demoAddress['port']) ? ':'.$demoAddress['port'] : '';
    if (is_string($demoHost) && $demoOrigin === 'https://'.$demoHost.$demoPort
        && filter_var($demoHost, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false) {
        $settings['apps']['apps'][0]['allowed_origins'][] = $demoHost;
    }
}
$settings['apps']['apps'][0]['accept_client_events_from'] = 'none';

return $settings;
