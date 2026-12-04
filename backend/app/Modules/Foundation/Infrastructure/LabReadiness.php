<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Infrastructure;

use App\Modules\Foundation\Readiness;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\DatabaseManager;
use Psr\Log\LoggerInterface;
use Throwable;

final class LabReadiness implements Readiness
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly RedisFactory $redis,
        private readonly LoggerInterface $log,
    ) {}

    public function available(): bool
    {
        $dependency = 'postgresql';
        try {
            $this->database->connection('pgsql')->selectOne('select 1 as available');
            $dependency = 'redis';
            // Probe the same logical connection as the application's Redis cache.
            $pong = $this->redis->connection('cache')->ping();

            if ($pong === true || strtoupper((string) $pong) === 'PONG') {
                return true;
            }
        } catch (Throwable) {
            // Only the dependency name belongs in logs. Driver messages may include credentials.
        }

        $this->log->warning('foundation.dependency_unavailable', ['dependency' => $dependency]);

        return false;
    }
}
