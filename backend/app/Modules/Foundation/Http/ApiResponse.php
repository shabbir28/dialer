<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

final class ApiResponse
{
    public static function requestId(Request $request): string
    {
        $id = $request->attributes->get('foundation.request_id');
        if ($id === null) {
            $supplied = $request->header('X-Request-ID');
            $id = is_string($supplied) && Str::isUuid($supplied) ? $supplied : (string) Str::uuid();
            $request->attributes->set('foundation.request_id', $id);
        }

        return $id;
    }

    public static function success(Request $request, array $data, int $status = 200): JsonResponse
    {
        return self::json($request, ['data' => $data], $status);
    }

    public static function page(Request $request, LengthAwarePaginator $page, ?callable $map = null): JsonResponse
    {
        $items = $page->items();

        return self::json($request, [
            'data' => array_values($map === null ? $items : array_map($map, $items)),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ], 200);
    }

    public static function error(Request $request, int $status, string $code, string $message, array $details = []): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            $error['details'] = $details;
        }

        return self::json($request, ['error' => $error], $status);
    }

    private static function json(Request $request, array $body, int $status): JsonResponse
    {
        $id = self::requestId($request);
        $body['meta'] = ['request_id' => $id] + ($body['meta'] ?? []);

        return new JsonResponse($body, $status, ['X-Request-ID' => $id, 'Cache-Control' => 'no-store']);
    }
}
