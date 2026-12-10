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

        return ApiResponse::page($request, $rows, fn (User $user) => [...$user->summary(), 'user_level' => $user->userLevel()]);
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
            'organization_id' => ['sometimes', 'integer:strict', 'min:1'],
            'extension_id' => ['sometimes', 'integer:strict', 'min:1'],
            'team_id' => ['sometimes', 'integer:strict', 'min:1'],
        ]);

        return ApiResponse::success($request, $this->admin->create($request, $values)->summary(), 201);
    }

    public function update(Request $request, int $user): JsonResponse
    {
        abort_unless($request->user()->hasPermission('identity.users.manage') || $request->user()->hasPermission('identity.users.manage_team'), 403);
        $changes = IdentityInput::read($request, [
            'name' => ['required_without:role', 'string', 'max:100'],
            'role' => ['required_without:name', 'string', PlatformRole::CODE_PATTERN],
        ]);

        return ApiResponse::success($request, $this->admin->change($request, $user, 'update', $changes)->summary());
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
            ->orderByDesc('id')->paginate($limit, ['id', 'actor_id', 'action', 'scope', 'resource_id', 'request_id', 'created_at'], 'page', $page);

        return ApiResponse::page($request, $rows, fn ($row) => [...(array) $row, 'created_at' => Carbon::parse($row->created_at)->toISOString()]);
    }
}
