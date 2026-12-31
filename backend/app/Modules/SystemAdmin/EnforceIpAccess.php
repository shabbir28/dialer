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
            // Nginx asks /internal/network-access before serving any page and needs a 403 to refuse. Everyone else gets the same
            // answer as an address that does not exist, so a network outside the allowlist cannot tell that Dialvora is here.
            return $request->is('internal/network-access')
                ? ApiResponse::error($request, 403, 'ip_not_allowed', 'This network is not allowed to access Dialvora.')
                : ApiResponse::error($request, 404, 'not_found', 'Not Found');
        }

        return $next($request);
    }
}
