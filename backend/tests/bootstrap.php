<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

// This key exists only for the lifetime of the suite.
$_ENV['APP_KEY'] = $_SERVER['APP_KEY'] = 'base64:'.base64_encode(random_bytes(32));
