<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class TestDatabaseIdentityTest extends TestCase
{
    public function test_the_live_connection_is_the_dedicated_loopback_test_database(): void
    {
        self::assertSame('testing', $this->app->environment());
        self::assertSame('UTC', DB::connection('pgsql')->scalar('show timezone'));
        $identity = DB::connection('pgsql')->selectOne(<<<'SQL'
            select current_database() as database_name, current_user as role_name,
                   host(inet_server_addr()) as address, inet_server_port() as port,
                   datistemplate as is_template, pg_get_userbyid(datdba) as owner
            from pg_database where datname = current_database()
            SQL);

        self::assertSame('dialer_test', $identity->database_name);
        self::assertSame('dialer_app', $identity->role_name);
        self::assertSame('dialer_app', $identity->owner);
        self::assertFalse($identity->is_template);
        self::assertContains($identity->address, ['127.0.0.1', '::1']);
        self::assertSame((int) config('database.connections.pgsql.port'), (int) $identity->port);
    }
}
