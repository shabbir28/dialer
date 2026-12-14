<?php

declare(strict_types=1);

namespace App\Modules\Integrations;

use App\Modules\Organizations\DirectoryAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireKeyOperation
{
    public function handle(Request $request, Closure $next, string $scope, string $moduleAbility): Response
    {
        $user = $request->user();
        $key = $user?->currentAccessToken();
        abort_unless($key instanceof ClientToken, 401);
        $organization = (int) $key->organization_id;
        abort_unless($user->active && $user->suspended_at === null && $user->hasPermission($moduleAbility, $organization) && $key->can($scope), 403);
        $write = !$request->isMethodSafe();
        $request->attributes->set('client.operation', [
            'key' => $key->getKey(), 'scope' => $scope,
            'abilities' => [$moduleAbility, 'organizations.read', $write ? 'organizations.manage' : 'organizations.read'],
        ]);
        try {
            DirectoryAccess::scope($user, $organization, $write ? 'manage' : 'view');
            // Existing controllers receive the tenant from the authenticated key, before URL identifiers.
            $route = $request->route();
            $ids = $route->parameters();
            foreach (array_keys($ids) as $name) {
                $route->forgetParameter($name);
            }
            $route->setParameter('organization', $organization);
            if (str_starts_with($scope, 'conferences:') && $route->getControllerClass() === \App\Modules\Workspace\ConfigurationController::class) {
                $route->setParameter('kind', 'conferences');
            }
            foreach ($ids as $name => $id) {
                $route->setParameter($name, $id);
            }
            return $next($request);
        } finally {
            $request->attributes->remove('client.operation');
        }
    }
}
