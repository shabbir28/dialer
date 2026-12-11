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

        // The user group's IP whitelist: the API list for token calls, the Agent list for agents and the Admin list for everyone else (a Super Admin is never locked out).
        $organization = $request->route('organization');
        if ($actor !== null && is_numeric($organization) && ! $actor->isSuperAdmin()) {
            $kind = $actor->currentAccessToken() ? 'api' : ($actor->isAgent() ? 'agent' : 'admin');
            abort_unless(\App\Modules\Organizations\IpAccess::allowed((int) $organization, (int) $actor->getKey(), $kind, (string) $request->ip()), 403, 'Your IP address is not allowed for your user group.');
        }

        return $next($request);
    }
}
