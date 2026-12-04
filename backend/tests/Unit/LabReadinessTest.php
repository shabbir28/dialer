<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Foundation\Infrastructure\LabReadiness;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

final class LabReadinessTest extends TestCase
{
    public function test_postgresql_failure_is_reported_without_querying_redis(): void
    {
        $database = $this->createMock(DatabaseManager::class);
        $connection = $this->createMock(Connection::class);
        $database->expects($this->once())->method('connection')->with('pgsql')->willReturn($connection);
        $connection->expects($this->once())->method('selectOne')->with('select 1 as available')
            ->willThrowException(new RuntimeException('synthetic-private-db-error'));
        $redis = $this->createMock(Factory::class);
        $redis->expects($this->never())->method('connection');
        $log = $this->createMock(LoggerInterface::class);
        $log->expects($this->once())->method('warning')
            ->with('foundation.dependency_unavailable', ['dependency' => 'postgresql']);

        self::assertFalse((new LabReadiness($database, $redis, $log))->available());
    }

    public function test_redis_connection_failure_is_reported_after_a_successful_database_query(): void
    {
        $database = $this->createMock(DatabaseManager::class);
        $connection = $this->createMock(Connection::class);
        $database->expects($this->once())->method('connection')->with('pgsql')->willReturn($connection);
        $connection->expects($this->once())->method('selectOne')->with('select 1 as available')
            ->willReturn((object) ['available' => 1]);
        $redis = $this->createMock(Factory::class);
        $redis->expects($this->once())->method('connection')->with('cache')
            ->willThrowException(new RuntimeException('synthetic-private-redis-error'));
        $log = $this->createMock(LoggerInterface::class);
        $log->expects($this->once())->method('warning')
            ->with('foundation.dependency_unavailable', ['dependency' => 'redis']);

        self::assertFalse((new LabReadiness($database, $redis, $log))->available());
    }
}
