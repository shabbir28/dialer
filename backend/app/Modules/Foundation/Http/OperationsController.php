<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http;

use App\Modules\Foundation\OpenApiDocument;
use App\Modules\Foundation\Readiness;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class OperationsController
{
    public function health(ProbeRequest $request): JsonResponse
    {
        return ApiResponse::success($request, ['status' => 'ok']);
    }

    public function ready(ProbeRequest $request, Readiness $readiness): JsonResponse
    {
        if (! $readiness->available()) {
            throw new ServiceUnavailableHttpException();
        }

        return ApiResponse::success($request, [
            'status' => 'ready',
            'checks' => ['postgresql' => 'up', 'redis' => 'up'],
        ]);
    }

    public function specification(OpenApiDocument $document): Response
    {
        return new Response($document->contents(), 200, ['Content-Type' => 'application/json']);
    }
}
