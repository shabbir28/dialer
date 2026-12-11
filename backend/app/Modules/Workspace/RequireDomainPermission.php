<?php

declare(strict_types=1);

namespace App\Modules\Workspace;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireDomainPermission
{
    public function handle(Request $request, Closure $next, string $domain): Response
    {
        // These POST requests carry private inputs in the body and return a read-only decision.
        $read = $request->isMethodSafe()
            || ($domain === 'leads' && $request->route()->getActionMethod() === 'search')
            || ($domain === 'compliance' && $request->route()->getActionMethod() === 'eligibility')
            || ($domain === 'campaigns' && $request->routeIs('scripts.preview'))
            || ($domain === 'leads' && $request->routeIs('filters.preview'))
            || ($domain === 'integrations' && $request->routeIs('integrations.preview'));
        $ability = $domain.'.'.($read ? 'read' : 'manage');
        $actor = $request->user();
        if ($request->routeIs('organizations.index') && ($actor?->isCustomRole() || $actor?->isAgent())) {
            $ability = 'softphone.read';
        }
        abort_unless($actor?->hasPermission($ability)
            && (!$actor->currentAccessToken() || $actor->tokenCan($ability)), 403);

        return $next($request);
    }
}
