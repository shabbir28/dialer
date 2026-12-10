<?php

declare(strict_types=1);

namespace App\Modules\SystemAdmin;

use App\Modules\Foundation\Http\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnforceIpAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('foundation.health', 'foundation.ready')) {
            return $next($request);
        }
        $policy = IpAccessPolicy::current();
        if (!$policy->permits(IpAccessPolicy::peer($request))) {
            return ApiResponse::error($request, 403, 'ip_not_allowed', 'This network is not allowed to access Dialvora.');
        }

        return $next($request);
    }
}
