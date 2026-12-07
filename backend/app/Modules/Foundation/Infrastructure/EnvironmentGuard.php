<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Infrastructure;

use Illuminate\Support\Env;
use InvalidArgumentException;
use SensitiveParameter;

final class EnvironmentGuard
{
    public static function validateConfigured(bool $requireKey = true): void
    {
        // libpq reads the process environment independently of Laravel's cached configuration.
        foreach (['PGHOSTADDR', 'PGSERVICE', 'PGSERVICEFILE', 'PGOPTIONS'] as $name) {
            $value = getenv($name, true);
            self::check($value === false || $value === '', $name);
        }

        // Cached configuration must agree with the explicitly selected environment, including Artisan's --env.
        $selected = Env::get('APP_ENV');
        self::check($selected === null || $selected === config('app.env'), 'APP_ENV');
        self::check(app()->environment() === config('app.env'), 'APP_ENV');
        self::validate([
            'app' => config('app'),
            'database' => config('database'),
            'cache' => config('cache'),
            'queue' => config('queue'),
            'dialer' => config('dialer'),
        ], $requireKey);
    }

    public static function validate(#[SensitiveParameter] array $settings, bool $requireKey = true): void
    {
        $environment = $settings['app']['env'] ?? null;
        self::check(in_array($environment, ['local', 'testing'], true), 'APP_ENV');
        self::check(($settings['dialer']['provider'] ?? null) === 'mock', 'TELEPHONY_PROVIDER');
        // Live click-to-call is opt-in: loopback Asterisk only, with credentials, and only to listed lab numbers.
        $calls = $settings['dialer']['call_provider'] ?? 'mock';
        self::check(in_array($calls, ['mock', 'asterisk'], true), 'DIALER_CALL_PROVIDER');
        if ($calls === 'asterisk') {
            $asterisk = $settings['dialer']['asterisk'] ?? [];
            self::check(in_array($asterisk['host'] ?? null, ['127.0.0.1', '::1', 'localhost'], true), 'ASTERISK_AMI_HOST');
            self::check(($asterisk['username'] ?? '') !== '' && strlen((string) ($asterisk['secret'] ?? '')) >= 16, 'ASTERISK_AMI_SECRET');
            self::check(($settings['dialer']['lab_destinations'] ?? []) !== [], 'DIALER_LAB_DESTINATIONS');
        }
        self::check(($settings['app']['cipher'] ?? null) === 'AES-256-CBC', 'app.cipher');

        $key = $settings['app']['key'] ?? null;
        if ($requireKey || ($key !== '' && $key !== null)) {
            self::check(self::validKey($key), 'APP_KEY');
        }

        $database = $settings['database'] ?? [];
        self::check(($database['default'] ?? null) === 'pgsql', 'DB_CONNECTION');
        self::check(array_keys($database['connections'] ?? []) === ['pgsql'], 'database.connections');
        $postgres = $database['connections']['pgsql'];
        self::check(($postgres['driver'] ?? null) === 'pgsql', 'database.connections.pgsql.driver');
        self::check(!isset($postgres['read']) && !isset($postgres['write']), 'database.read/write');
        self::check(!isset($postgres['connect_via_database']) && !isset($postgres['connect_via_port']), 'database.connect_via');
        self::check(($postgres['url'] ?? '') === '', 'DB_URL');
        self::checkLocalEndpoint($postgres, 'PostgreSQL');
        $name = $postgres['database'] ?? null;
        $user = $postgres['username'] ?? null;
        if ($environment === 'testing') {
            self::check($name === 'dialer_test', 'DB_DATABASE (testing)');
            self::check($user === 'dialer_app', 'DB_USERNAME');
        } else {
            // Laravel interpolates dbname into its PDO DSN. Accept plain identifiers only.
            self::check(self::validIdentifier($name)
                && ! in_array(strtolower($name), ['dialer_test', 'postgres', 'template0', 'template1'], true), 'DB_DATABASE (local)');
            self::check(self::validIdentifier($user), 'DB_USERNAME');
        }

        $store = $settings['cache']['stores']['redis'] ?? [];
        $cacheDriver = $settings['cache']['default'] ?? null;
        self::check(in_array($cacheDriver, ['redis', 'file'], true)
            && ($settings['cache']['stores'][$cacheDriver]['driver'] ?? null) === $cacheDriver, 'CACHE_STORE');
        self::check(($store['connection'] ?? null) === 'cache' && ($store['lock_connection'] ?? null) === 'cache', 'cache Redis connection');
        $queue = $settings['queue']['connections']['redis'] ?? [];
        $queueDriver = $settings['queue']['default'] ?? null;
        self::check(in_array($queueDriver, ['redis', 'sync'], true)
            && ($settings['queue']['connections'][$queueDriver]['driver'] ?? null) === $queueDriver, 'QUEUE_CONNECTION');
        self::check(($queue['connection'] ?? null) === 'default', 'queue Redis connection');

        $redis = $database['redis'] ?? [];
        self::check(($redis['client'] ?? null) === 'predis', 'REDIS_CLIENT');
        $expectedPrefix = $environment === 'testing' ? 'dialer_test:' : 'dialer_dev:';
        self::check(($redis['options']['prefix'] ?? null) === $expectedPrefix, 'Redis key prefix');
        foreach (['default', 'cache'] as $name) {
            $connection = $redis[$name] ?? [];
            self::check(($connection['url'] ?? '') === '', 'REDIS_URL');
            self::check(($connection['scheme'] ?? null) === 'tcp', 'Redis scheme');
            self::checkLocalEndpoint($connection, 'Redis '.$name);
        }
        $queueIndex = $environment === 'testing' ? 2 : 0;
        self::check(($redis['default']['database'] ?? null) === $queueIndex, 'Redis queue database');
        self::check(($redis['cache']['database'] ?? null) === $queueIndex + 1, 'Redis cache database');
    }

    private static function validKey(#[SensitiveParameter] mixed $key): bool
    {
        if (!is_string($key)) {
            return false;
        }

        $bytes = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;

        return is_string($bytes) && strlen($bytes) === 32;
    }

    private static function validIdentifier(#[SensitiveParameter] mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]{0,62}\z/', $value) === 1;
    }

    private static function checkLocalEndpoint(#[SensitiveParameter] array $connection, string $name): void
    {
        self::check(in_array($connection['host'] ?? null, ['127.0.0.1', '::1', 'localhost'], true), $name.' host');
        $port = $connection['port'] ?? null;
        $numeric = is_int($port) || (is_string($port) && ctype_digit($port));
        self::check($numeric && (int) $port >= 1 && (int) $port <= 65535, $name.' port');
    }

    private static function check(bool $valid, string $setting): void
    {
        if (!$valid) {
            throw new InvalidArgumentException("Invalid isolated dialer setting: {$setting}.");
        }
    }
}
