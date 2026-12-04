<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Tests\Integration\ResponseContract;

abstract class TestCase extends LaravelTestCase
{
    protected function createTestResponse($response, $request)
    {
        if (ResponseContract::enabled() && $request->route() && $request->is('api/v1/*')) {
            ResponseContract::verify(
                $request->method(), $request->route()->uri(), $response->getStatusCode(),
                $response->headers->get('Content-Type'), $response->headers->get('X-Request-ID'),
                (string) $response->getContent(),
            );
        }

        return parent::createTestResponse($response, $request);
    }
}
