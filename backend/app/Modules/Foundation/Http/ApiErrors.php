<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class ApiErrors
{
    public static function report(Throwable $error): void
    {
        // Exception messages and traces can include DSNs, submitted values or SQL.
        $write = static fn () => Log::error('foundation.exception', ['exception_type' => get_class($error)]);
        if (! app()->bound('request')) {
            $write();

            return;
        }

        // The HTTP kernel binds its request before booting providers or entering middleware.
        Context::scope($write, ['request_id' => ApiResponse::requestId(app('request'))]);
    }

    public static function render(Throwable $error, Request $request): JsonResponse
    {
        if ($error instanceof ValidationException) {
            return ApiResponse::error($request, 422, 'validation_failed', 'Request validation failed.', $error->errors());
        }

        $status = match (true) {
            $error instanceof HttpExceptionInterface => $error->getStatusCode(),
            $error instanceof AuthenticationException => 401,
            $error instanceof AuthorizationException => 403,
            default => 500,
        };
        $code = match ($status) {
            400 => 'bad_request',
            401 => 'unauthenticated',
            403 => 'forbidden',
            404 => 'not_found',
            405 => 'method_not_allowed',
            409 => 'conflict',
            410 => 'gone',
            419 => 'csrf_mismatch',
            429 => 'too_many_requests',
            500 => 'internal_error',
            503 => 'service_unavailable',
            default => 'http_error',
        };
        $message = Response::$statusTexts[$status] ?? 'Request failed.';
        if ($status === 401 && $request->hasSession()) {
            // An administrator ended this browser's session from the live monitor: say so instead of a plain "unauthenticated".
            $notice = Cache::get('forced_logout.'.$request->session()->getId());
            if (is_array($notice) && is_string($notice['message'] ?? null)) {
                $code = 'signed_out_by_admin';
                $message = $notice['message'];
            }
        }
        $response = ApiResponse::error($request, $status, $code, $message);
        if ($error instanceof HttpExceptionInterface) {
            foreach ($error->getHeaders() as $key => $value) {
                if (in_array(strtolower($key), ['allow', 'retry-after', 'www-authenticate'], true)) {
                    // Throttle exceptions carry Retry-After as an integer; Symfony accepts only strings.
                    $response->headers->set($key, is_array($value) ? array_map('strval', $value) : (string) $value);
                }
            }
        }

        return $response;
    }
}
