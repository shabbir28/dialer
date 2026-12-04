<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Foundation\Readiness;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class FoundationApiTest extends TestCase
{
    public function test_foundation_exposes_only_its_three_public_operations(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => $route->named('foundation.*'))
            ->map(fn ($route) => $route->uri())->all();
        self::assertEqualsCanonicalizing(['api/v1/health', 'api/v1/ready', 'api/v1/openapi.json'], $uris);
    }

    public function test_liveness_does_not_touch_dependencies_and_preserves_the_request_id(): void
    {
        $this->mock(Readiness::class)->shouldNotReceive('available');
        $id = (string) Str::uuid();
        $this->withHeader('X-Request-ID', $id)->get('/api/v1/health')
            ->assertOk()->assertHeader('X-Request-ID', $id)
            ->assertExactJson(['data' => ['status' => 'ok'], 'meta' => ['request_id' => $id]]);
    }

    public function test_successful_readiness_lists_the_verified_dependencies(): void
    {
        $this->mock(Readiness::class)->shouldReceive('available')->once()->andReturn(true);
        $response = $this->withHeader('X-Request-ID', 'invalid')->get('/api/v1/ready')->assertOk();
        $id = $response->json('meta.request_id');
        self::assertTrue(Str::isUuid($id));
        $response->assertHeader('X-Request-ID', $id)->assertExactJson([
            'data' => ['status' => 'ready', 'checks' => ['postgresql' => 'up', 'redis' => 'up']],
            'meta' => ['request_id' => $id],
        ]);
    }

    public function test_unavailable_dependencies_return_a_correlated_safe_error(): void
    {
        $this->mock(Readiness::class)->shouldReceive('available')->once()->andReturn(false);
        $response = $this->get('/api/v1/ready')->assertStatus(503)->assertJsonPath('error.code', 'service_unavailable');
        $response->assertHeader('X-Request-ID', $response->json('meta.request_id'))->assertJsonMissingPath('error.details');
        self::assertTrue(Str::isUuid($response->json('meta.request_id')));
    }

    public static function probes(): array
    {
        return [['health'], ['ready']];
    }

    #[DataProvider('probes')]
    public function test_unexpected_query_returns_validation_error_before_probing(string $probe): void
    {
        $this->mock(Readiness::class)->shouldNotReceive('available');
        $this->get('/api/v1/'.$probe.'?extra=synthetic-value')->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonPath('error.details.query.0', 'This endpoint accepts no query parameters.')
            ->assertDontSee('synthetic-value');
    }

    public function test_route_errors_use_the_api_contract_without_content_negotiation(): void
    {
        $this->get('/api/v1/missing')->assertNotFound()->assertJsonPath('error.code', 'not_found');
        $response = $this->post('/api/v1/health')->assertStatus(405)->assertJsonPath('error.code', 'method_not_allowed');
        self::assertStringContainsString('GET', $response->headers->get('Allow'));
    }

    public function test_unexpected_errors_hide_exception_messages(): void
    {
        $stream = fopen('php://memory', 'w+');
        $channel = config('logging.channels.foundation');
        $channel['with']['stream'] = $stream;
        config(['logging.default' => 'test_capture', 'logging.channels.test_capture' => $channel]);
        Route::get('/api/v1/test-only', function (): never {
            throw new RuntimeException('synthetic-private-value');
        });
        $response = $this->get('/api/v1/test-only')->assertStatus(500)->assertJsonPath('error.code', 'internal_error')
            ->assertDontSee('synthetic-private-value');
        rewind($stream);
        $log = stream_get_contents($stream);
        self::assertStringNotContainsString('synthetic-private-value', $log);
        $records = array_map(
            fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_filter(explode("\n", trim($log))),
        );
        self::assertContains('foundation.exception', array_column($records, 'message'));
        self::assertContains('foundation.http_request', array_column($records, 'message'));
        foreach ($records as $record) {
            self::assertSame($response->json('meta.request_id'), $record['extra']['request_id']);
        }
        Log::forgetChannel('test_capture');
        fclose($stream);
    }

    public function test_served_and_exported_documents_match_the_contract(): void
    {
        $source = file_get_contents(resource_path('openapi/v1.json'));
        $response = $this->get('/api/v1/openapi.json')->assertOk()->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('openapi', '3.1.0');
        self::assertSame($source, $response->getContent());
        self::assertTrue(Str::isUuid($response->headers->get('X-Request-ID')));
        $this->withoutMockingConsoleOutput();
        self::assertSame(0, $this->artisan('openapi:export'));
        self::assertSame($source, \Illuminate\Support\Facades\Artisan::output());
    }
}
