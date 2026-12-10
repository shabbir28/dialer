<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Foundation\Http\ApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class SessionController
{
    public function csrf(Request $request): JsonResponse
    {
        IdentityInput::read($request, []);

        return ApiResponse::success($request, ['csrf' => true]);
    }

    public function login(Request $request): JsonResponse
    {
        $credentials = IdentityInput::read($request, [
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'max:255'],
        ]);
        $guard = Auth::guard('web');
        if (! $guard->attempt([...$credentials, 'active' => true])) {
            throw new AuthenticationException();
        }
        $request->session()->regenerate();
        $user = $guard->user();
        \Illuminate\Support\Facades\DB::table('organization_memberships')->where('user_id', $user->id)->update(['agent_status_at' => now()]);
        $request->session()->put([
            'identity.version' => $user->session_version,
            'identity.expires_at' => now()->addHours(8)->timestamp,
        ]);
        // Sign-ins and sign-outs make the VICIdial-style Time Sheet.
        AuditTrail::recordFor($user->id, 'identity.session.signed_in', 'platform', $user->id, ApiResponse::requestId($request));

        return $this->identity($request, $user);
    }

    public function me(Request $request): JsonResponse
    {
        IdentityInput::read($request, []);

        return $this->identity($request, $request->user());
    }

    public function logout(Request $request): JsonResponse
    {
        IdentityInput::read($request, []);
        if ($request->user() !== null) {
            AuditTrail::record($request, 'identity.session.signed_out', 'platform', $request->user()->id);
        }
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return ApiResponse::success($request, ['signed_out' => true]);
    }

    private function identity(Request $request, User $user): JsonResponse
    {
        return ApiResponse::success($request, [...$user->summary(), 'permissions' => $user->permissions()]);
    }
}
