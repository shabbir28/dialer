<?php

declare(strict_types=1);

namespace App\Modules\SystemAdmin;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Identity\AuditTrail;
use App\Modules\Identity\IdentityInput;
use App\Modules\Identity\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class IpAccessController
{
    public function show(Request $request): JsonResponse
    {
        Gate::authorize('manageNetworkAccess', User::class);
        IdentityInput::read($request, []);
        $peer = IpAccessPolicy::peer($request);
        abort_if($peer === null, 503);

        return ApiResponse::success($request, IpAccessPolicy::current()->summary($peer));
    }

    public function update(Request $request): JsonResponse
    {
        Gate::authorize('manageNetworkAccess', User::class);
        $input = IdentityInput::read($request, [
            'enabled' => ['required', 'boolean:strict'],
            'addresses' => ['present', 'array', 'list', 'max:128'],
            'addresses.*' => ['required', 'string', 'ip'],
            // Where each address is (office, VPN...), in the same order; optional.
            'labels' => ['sometimes', 'array', 'list', 'max:128'],
            'labels.*' => ['nullable', 'string', 'max:80'],
            'expected_revision' => ['required', 'integer:strict', 'min:1'],
        ]);
        $peer = IpAccessPolicy::peer($request);
        abort_if($peer === null, 503);
        $policy = DB::transaction(function () use ($request, $input, $peer): IpAccessPolicy {
            $policy = IpAccessPolicy::current(true);
            abort_unless($policy->permits($peer), 403);
            abort_if($policy->revision !== $input['expected_revision'], 409);
            $policy->replace($input['enabled'], $input['addresses'], $peer, $input['labels'] ?? null);
            if ($policy->wasChanged()) {
                AuditTrail::record($request, 'security.ip_allowlist.updated', 'security', 1);
            }
            return $policy;
        }, 3);

        return ApiResponse::success($request, $policy->summary($peer));
    }

    /** A new access link (the old one stops working at once). */
    public function createAccessLink(Request $request): JsonResponse
    {
        return $this->accessLink($request, \Illuminate\Support\Str::random(40), 'security.ip_allowlist.access_link_created');
    }

    /** No access link: every network outside the allowlist sees nothing. */
    public function closeAccessLink(Request $request): JsonResponse
    {
        return $this->accessLink($request, null, 'security.ip_allowlist.access_link_closed');
    }

    private function accessLink(Request $request, ?string $token, string $action): JsonResponse
    {
        Gate::authorize('manageNetworkAccess', User::class);
        IdentityInput::read($request, []);
        $peer = IpAccessPolicy::peer($request);
        abort_if($peer === null, 503);
        $policy = DB::transaction(function () use ($request, $token, $action, $peer): IpAccessPolicy {
            $policy = IpAccessPolicy::current(true);
            abort_unless($policy->permits($peer), 403);
            $policy->portal_token = $token;
            $policy->save();
            AuditTrail::record($request, $action, 'security', 1);

            return $policy;
        }, 3);

        return ApiResponse::success($request, $policy->summary($peer));
    }
}
