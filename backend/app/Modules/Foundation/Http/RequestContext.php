<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

final class RequestContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = ApiResponse::requestId($request);
        Context::add('request_id', $id);

        try {
            $response = $next($request);
            $response->headers->set('X-Request-ID', $id);
            Log::info('foundation.http_request', [
                'route' => $request->route()?->getName() ?? 'unmatched',
                'status' => $response->getStatusCode(),
            ]);

            return $response;
        } finally {
            Context::forget('request_id');
        }
    }
}
