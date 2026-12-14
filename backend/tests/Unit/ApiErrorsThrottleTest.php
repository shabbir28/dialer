<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Foundation\Http\ApiErrors;
use Illuminate\Http\Request;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Tests\TestCase;

final class ApiErrorsThrottleTest extends TestCase
{
    public function test_throttled_request_renders_429_with_retry_after(): void
    {
        // The rate limiter sets Retry-After as an integer; rendering used to raise a TypeError (HTTP 500).
        $error = new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => 37, 'X-RateLimit-Limit' => 5]);

        $response = ApiErrors::render($error, Request::create('/api/v1/auth/login', 'POST'));

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('37', $response->headers->get('Retry-After'));
        self::assertNull($response->headers->get('X-RateLimit-Limit'));
        $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('too_many_requests', $body['error']['code']);
    }

    public function test_sixth_login_attempt_in_a_minute_is_rate_limited_not_a_server_error(): void
    {
        $codes = [];
        for ($i = 0; $i < 7; $i++) {
            $request = Request::create('/api/v1/auth/login', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{}');
            $codes[] = $this->app->make(\Illuminate\Contracts\Http\Kernel::class)->handle($request)->getStatusCode();
        }

        self::assertNotContains(500, $codes);
        self::assertContains(429, $codes);
    }
}
