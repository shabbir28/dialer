<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Foundation\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class UserController
{
    public function __construct(private readonly UserAdmin $admin) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', User::class);
        [$page, $limit] = IdentityInput::pagination($request);
        $rows = User::query()->visibleInIdentityDirectory($request->user())->with('customPlatformRole')
            ->orderBy('id')->paginate($limit, ['*'], 'page', $page);

        return ApiResponse::page($request, $rows, fn (User $user) => $user->summary());
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', User::class);
        $values = IdentityInput::read($request, [
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'max:254', 'email:rfc', 'ends_with:@goconnectivo.com'],
            'password' => ['bail', 'required', 'string', 'min:8', function (string $key, string $value, $fail): void {
                if (strlen($value) > 72 || str_contains($value, "\0")) {
                    $fail('Use a password of up to 72 bytes without null characters.');
                }
            }],
            'role' => ['required', 'string', PlatformRole::CODE_PATTERN],
            'level' => ['sometimes', 'integer:strict', 'between:1,9'],
            'organization_id' => ['sometimes', 'integer:strict', 'min:1'],
            'extension_id' => ['sometimes', 'integer:strict', 'min:1'],
            'team_id' => ['sometimes', 'integer:strict', 'min:1'],
        ]);

        return ApiResponse::success($request, $this->admin->create($request, $values)->summary(), 201);
    }

    public function update(Request $request, int $user): JsonResponse
    {
        Gate::authorize('manage', User::class);
        $changes = IdentityInput::read($request, [
            'name' => ['required_without_all:role,level', 'string', 'max:100'],
            'role' => ['required_without_all:name,level', 'string', PlatformRole::CODE_PATTERN],
            'level' => ['required_without_all:name,role', 'integer:strict', 'between:1,9'],
        ]);

        return ApiResponse::success($request, $this->admin->change($request, $user, 'update', $changes)->summary());
    }

    public function suspend(Request $request, int $user): JsonResponse
    {
        IdentityInput::read($request, []);

        return ApiResponse::success($request, $this->admin->change($request, $user, 'suspend')->summary());
    }

    public function resume(Request $request, int $user): JsonResponse
    {
        IdentityInput::read($request, []);

        return ApiResponse::success($request, $this->admin->change($request, $user, 'resume')->summary());
    }

    /** Sign-in history of one visible user. */
    public function loginHistory(Request $request, int $user): JsonResponse
    {
        Gate::authorize('viewAny', User::class);
        $target = User::query()->visibleInIdentityDirectory($request->user())->findOrFail($user);
        [$page, $limit] = IdentityInput::pagination($request);

        return ApiResponse::page($request, LoginHistory::rows($target->id, $page, $limit), fn ($row) => [...(array) $row, 'created_at' => Carbon::parse($row->created_at)->toISOString()]);
    }

    /** The signed-in user's own sign-in history. */
    public function myLoginHistory(Request $request): JsonResponse
    {
        [$page, $limit] = IdentityInput::pagination($request);

        return ApiResponse::page($request, LoginHistory::rows($request->user()->id, $page, $limit), fn ($row) => [...(array) $row, 'created_at' => Carbon::parse($row->created_at)->toISOString()]);
    }

    public function deactivate(Request $request, int $user): JsonResponse
    {
        IdentityInput::read($request, []);

        return ApiResponse::success($request, $this->admin->change($request, $user, 'deactivate')->summary());
    }

    public function destroy(Request $request, int $user): JsonResponse
    {
        IdentityInput::read($request, []);

        return ApiResponse::success($request, ['id' => $this->admin->change($request, $user, 'delete')->id, 'deleted' => true]);
    }

    public function revoke(Request $request, int $user): JsonResponse
    {
        IdentityInput::read($request, []);
        $this->admin->change($request, $user, 'revokeSessions');

        return ApiResponse::success($request, ['revoked' => true]);
    }

    public function audit(Request $request): JsonResponse
    {
        Gate::authorize('readAudit', User::class);
        [$page, $limit] = IdentityInput::pagination($request);
        $rows = DB::table('identity_audit_events')->where('scope', 'platform')
            ->orderByDesc('id')->paginate($limit, ['id', 'actor_id', 'action', 'scope', 'resource_id', 'request_id', 'created_at', 'details'], 'page', $page);

        return ApiResponse::page($request, $rows, fn ($row) => [...(array) $row, 'details' => $row->details === null ? null : json_decode($row->details, true),
            'created_at' => Carbon::parse($row->created_at)->toISOString()]);
    }
}
