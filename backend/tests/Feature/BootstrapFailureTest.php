<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class BootstrapFailureTest extends TestCase
{
    public static function incomingIds(): array
    {
        return [['521caba2-211a-4d74-b746-4cb057e70205'], ['invalid']];
    }

    public function test_initial_key_generation_also_rejects_libpq_target_overrides(): void
    {
        $process = new Process([PHP_BINARY, 'artisan', 'key:generate', '--show', '--no-interaction'], dirname(__DIR__, 2), [
            'APP_ENV' => 'testing',
            'APP_CONFIG_CACHE' => 'bootstrap/cache/config.phpunit.php',
            'APP_KEY' => '',
            'DB_DATABASE' => 'dialer_test',
            'PGHOSTADDR' => '127.0.0.2',
        ]);
        $process->run();

        self::assertFalse($process->isSuccessful());
        self::assertStringContainsString('Invalid isolated dialer setting: PGHOSTADDR.', $process->getOutput().$process->getErrorOutput());
    }

    #[DataProvider('incomingIds')]
    public function test_pre_middleware_failure_uses_the_same_uuid_in_log_header_and_body(string $input): void
    {
        // A fresh kernel exercises the guard before middleware. No dependency connection is needed.
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $request = Illuminate\Http\Request::create('/api/v1/health', 'GET', server: ['HTTP_X_REQUEST_ID' => $argv[1]]);
            $response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
            echo json_encode([$response->getStatusCode(), $response->headers->get('X-Request-ID'), $response->getData(true)], JSON_THROW_ON_ERROR);
            PHP;
        $process = new Process([PHP_BINARY, '-r', $script, '--', $input], dirname(__DIR__, 2), [
            'APP_ENV' => 'testing',
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            'APP_CONFIG_CACHE' => 'bootstrap/cache/config.phpunit.php',
            'DB_DATABASE' => 'dialer_dev',
        ]);
        $process->mustRun();

        [$status, $id, $body] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(500, $status);
        self::assertTrue(Str::isUuid($id));
        if (Str::isUuid($input)) {
            self::assertSame($input, $id);
        }
        self::assertSame($id, $body['meta']['request_id']);
        self::assertSame('internal_error', $body['error']['code']);
        $records = array_map(
            fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            preg_split('/\R/', trim($process->getErrorOutput())),
        );
        $records = array_column($records, null, 'message');
        self::assertSame($id, $records['foundation.exception']['extra']['request_id']);
    }
}
