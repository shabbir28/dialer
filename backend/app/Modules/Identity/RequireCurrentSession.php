<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class RequireCurrentSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $session = $request->session();
        if (! $user instanceof User || ! $user->active || $user->suspended_at !== null || $session->get('identity.version') !== $user->session_version
            || $session->get('identity.expires_at', 0) <= now()->timestamp) {
            Auth::guard('web')->logout();
            $session->invalidate();
            $session->regenerateToken();

            throw new AuthenticationException();
        }

        return $next($request);
    }
}
