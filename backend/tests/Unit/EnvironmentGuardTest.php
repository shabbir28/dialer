<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Foundation\Infrastructure\EnvironmentGuard;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class EnvironmentGuardTest extends TestCase
{
    public function test_effective_testing_configuration_is_isolated(): void
    {
        EnvironmentGuard::validateConfigured();

        self::assertSame('testing', config('app.env'));
        self::assertSame('dialer_test', config('database.connections.pgsql.database'));
        self::assertSame(['pgsql'], array_keys(config('database.connections')));
    }

    #[DataProvider('invalidSettings')]
    public function test_rejects_invalid_effective_configuration(string $path, mixed $value, string $label): void
    {
        config([$path => $value]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid isolated dialer setting: {$label}.");

        EnvironmentGuard::validateConfigured();
    }

    public static function invalidSettings(): iterable
    {
        yield 'production' => ['app.env', 'production', 'APP_ENV'];
        yield 'provider' => ['dialer.provider', 'native', 'TELEPHONY_PROVIDER'];
        yield 'call provider' => ['dialer.call_provider', 'native', 'DIALER_CALL_PROVIDER'];
        yield 'live calls without credentials' => ['dialer.call_provider', 'asterisk', 'ASTERISK_AMI_SECRET'];
        yield 'missing key' => ['app.key', '', 'APP_KEY'];
        yield 'short key' => ['app.key', 'invalid', 'APP_KEY'];
        yield 'malformed encoded key' => ['app.key', 'base64:!', 'APP_KEY'];
        yield 'unexpected cipher' => ['app.cipher', 'AES-128-CBC', 'app.cipher'];
        yield 'database driver' => ['database.default', 'mysql', 'DB_CONNECTION'];
        yield 'additional named connection' => ['database.connections.alternate', [], 'database.connections'];
        yield 'default connection type' => ['database.connections.pgsql.driver', 'sqlite', 'database.connections.pgsql.driver'];
        yield 'database URL override' => ['database.connections.pgsql.url', 'postgresql://secret.invalid', 'DB_URL'];
        yield 'remote database host' => ['database.connections.pgsql.host', 'db.invalid', 'PostgreSQL host'];
        yield 'invalid database port' => ['database.connections.pgsql.port', 65536, 'PostgreSQL port'];
        yield 'database port is not decimal' => ['database.connections.pgsql.port', '12.5', 'PostgreSQL port'];
        yield 'unexpected database' => ['database.connections.pgsql.database', 'postgres', 'DB_DATABASE (testing)'];
        yield 'test cannot target dev' => ['database.connections.pgsql.database', 'dialer_dev', 'DB_DATABASE (testing)'];
        yield 'database user' => ['database.connections.pgsql.username', 'postgres', 'DB_USERNAME'];
        yield 'separate reader' => ['database.connections.pgsql.read', ['host' => 'db.invalid'], 'database.read/write'];
        yield 'alternate database' => ['database.connections.pgsql.connect_via_database', 'other', 'database.connect_via'];
        yield 'unconfigured store' => ['cache.default', 'database', 'CACHE_STORE'];
        yield 'non-cache Redis' => ['cache.stores.redis.connection', 'default', 'cache Redis connection'];
        yield 'unexpected queue' => ['queue.default', 'database', 'QUEUE_CONNECTION'];
        yield 'non-Predis client' => ['database.redis.client', 'phpredis', 'REDIS_CLIENT'];
        yield 'shared Redis prefix' => ['database.redis.options.prefix', '', 'Redis key prefix'];
        yield 'Redis cache URL override' => ['database.redis.cache.url', 'redis://secret.invalid', 'REDIS_URL'];
        yield 'Redis queue host' => ['database.redis.default.host', 'redis.invalid', 'Redis default host'];
        yield 'Redis cache host' => ['database.redis.cache.host', 'redis.invalid', 'Redis cache host'];
        yield 'Redis cache port' => ['database.redis.cache.port', '0', 'Redis cache port'];
        yield 'shared cache database' => ['database.redis.cache.database', 1, 'Redis cache database'];
    }

    public function test_initial_key_generation_permits_a_missing_key(): void
    {
        config(['app.key' => null]);
        EnvironmentGuard::validateConfigured(false);

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        EnvironmentGuard::validateConfigured();

        config(['app.key' => 'wrong-length']);
        $this->expectException(InvalidArgumentException::class);
        EnvironmentGuard::validateConfigured(false);
    }

    private function localSettings(): array
    {
        $settings = [];
        foreach (['app', 'database', 'cache', 'queue', 'dialer'] as $key) {
            $settings[$key] = config($key);
        }
        $settings['app']['env'] = 'local';
        $settings['database']['connections']['pgsql']['database'] = 'fixture.Project-01';
        $settings['database']['connections']['pgsql']['username'] = 'fixture_owner';
        $settings['database']['redis']['options']['prefix'] = 'dialer_dev:';
        $settings['database']['redis']['default']['database'] = 0;
        $settings['database']['redis']['cache']['database'] = 1;

        return $settings;
    }

    public function test_local_accepts_an_application_owned_database_and_role(): void
    {
        EnvironmentGuard::validate($this->localSettings());
        $this->addToAssertionCount(1);
    }

    public static function forbiddenLocalTargets(): array
    {
        return [
            ['database', 'dialer_test'], ['database', 'DIALER_TEST'], ['database', 'postgres'],
            ['database', 'template0'], ['database', 'Template1'], ['database', ''], ['database', str_repeat('a', 64)],
            ['database', "sample'host=foo"], ['database', 'sample;service=other'], ['database', 'sample\\other'],
            ['database', "sample\0other"], ['database', "sample\nother"],
            ['username', ''], ['username', 'user;hostaddr=other'], ['username', str_repeat('a', 64)],
        ];
    }

    #[DataProvider('forbiddenLocalTargets')]
    public function test_local_denies_reserved_and_unsafe_identifiers(string $field, string $value): void
    {
        $settings = $this->localSettings();
        $settings['database']['connections']['pgsql'][$field] = $value;
        $label = $field === 'database' ? 'DB_DATABASE (local)' : 'DB_USERNAME';
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid isolated dialer setting: '.$label.'.');
        EnvironmentGuard::validate($settings);
    }

    public function test_selected_testing_environment_rejects_a_cached_local_configuration(): void
    {
        $this->app->instance('env', 'local');
        config(['app.env' => 'local']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid isolated dialer setting: APP_ENV.');
        EnvironmentGuard::validateConfigured();
    }

    public static function libpqOverrides(): array
    {
        return [['PGHOSTADDR'], ['PGSERVICE'], ['PGSERVICEFILE'], ['PGOPTIONS']];
    }

    #[DataProvider('libpqOverrides')]
    public function test_rejects_inherited_libpq_overrides_even_during_setup(string $name): void
    {
        $previous = getenv($name, true);
        putenv($name.'=synthetic-override');
        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('Invalid isolated dialer setting: '.$name.'.');
            EnvironmentGuard::validateConfigured(false);
        } finally {
            putenv($previous === false ? $name : $name.'='.$previous);
        }
    }

    public function test_rejects_an_artisan_environment_override(): void
    {
        $this->app->instance('env', 'production');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid isolated dialer setting: APP_ENV.');

        EnvironmentGuard::validateConfigured();
    }
}
