<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Foundation\Infrastructure\EnvironmentGuard;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tests\TestCase;

final class LocalFallbackTest extends TestCase
{
    public function test_synchronous_queue_and_file_cache_work_through_laravel_contracts(): void
    {
        config(['cache.default' => 'file', 'queue.default' => 'sync']);
        EnvironmentGuard::validateConfigured();
        $key = 'fallback:'.Str::uuid();
        $cache = app(CacheFactory::class)->store();
        try {
            Bus::dispatch(new WriteTestCache($key));
            self::assertSame('processed', $cache->get($key));
        } finally {
            $cache->forget($key);
        }
    }
}

final class WriteTestCache implements ShouldQueue
{
    public function __construct(public string $key) {}

    public function handle(CacheFactory $cache): void
    {
        $cache->store()->put($this->key, 'processed', 60);
    }
}
