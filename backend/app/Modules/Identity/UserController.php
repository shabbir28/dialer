<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Foundation\Http\ApiRequest;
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
        $input = IdentityInput::read($request, UserDirectory::rules());
        $query = User::query()->visibleInIdentityDirectory($request->user())->with('customPlatformRole');
        $rows = UserDirectory::apply($query, $request, $request->user(), $input)
            ->orderBy('users.id')->paginate((int) ($input['per_page'] ?? 25), ['users.*'], 'page', (int) ($input['page'] ?? 1));
        $decorated = collect(UserDirectory::rows($rows->items(), $request->user()))->keyBy('id');

        return ApiResponse::page($request, $rows, fn (User $user) => $decorated[$user->id]);
    }

    public function show(Request $request, int $user): JsonResponse
    {
        Gate::authorize('viewAny', User::class);
        $target = User::query()->visibleInIdentityDirectory($request->user())->with('customPlatformRole')->findOrFail($user);

        return ApiResponse::success($request, [...UserDirectory::rows([$target], $request->user())[0], 'permissions' => $target->permissions()]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', User::class);
        $values = IdentityInput::read($request, [
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'max:254', 'email:rfc', 'ends_with:@goconnectivo.com'],
            'password' => ['bail', 'required', 'string', 'min:'.max(8, app(\App\Modules\SystemAdmin\PlatformSettings::class)->int('user_password_min_length')), function (string $key, string $value, $fail): void {
                if (strlen($value) > 72 || str_contains($value, "\0")) {
                    $fail('Use a password of up to 72 bytes without null characters.');
                }
            }],
            'role' => ['required', 'string', PlatformRole::CODE_PATTERN],
            'level' => ['sometimes', 'integer:strict', 'between:1,8'],
            'organization_id' => ['sometimes', 'integer:strict', 'min:1'],
            'extension_id' => ['sometimes', 'integer:strict', 'min:1'],
            'did' => ['sometimes', 'string', 'regex:/\A[0-9]{7,15}\z/'],
            'inbound_did' => ['sometimes', 'string', 'regex:/\A[0-9]{7,15}\z/'],
            'outbound_did' => ['sometimes', 'string', 'regex:/\A[0-9]{7,15}\z/'],
            'extension_number' => ['sometimes', 'string', 'regex:/\A[0-9]{3,8}\z/'],
            'team_id' => ['sometimes', 'integer:strict', 'min:1'],
            'team_lead_id' => ['sometimes', 'integer:strict', 'min:1'],
        ]);

        return ApiResponse::success($request, $this->admin->create($request, $values)->summary(), 201);
    }

    public function update(Request $request, int $user): JsonResponse
    {
        abort_unless($request->user()->hasPermission('identity.users.manage') || $request->user()->hasPermission('identity.users.manage_team') || $request->user()->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION), 403);
        $changes = IdentityInput::read($request, [
            'name' => ['required_without_all:role,level,receives_queue_calls,inbound_answer', 'string', 'max:100'],
            'role' => ['required_without_all:name,level,receives_queue_calls,inbound_answer', 'string', PlatformRole::CODE_PATTERN],
            'level' => ['required_without_all:name,role,receives_queue_calls,inbound_answer', 'integer:strict', 'between:1,8'],
            'receives_queue_calls' => ['required_without_all:name,role,level,inbound_answer', 'boolean:strict'],
            'inbound_answer' => ['required_without_all:name,role,level,receives_queue_calls', 'string', 'in:direct,ring'],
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
        $input = IdentityInput::read($request, ApiRequest::paginationRules() + ['resource_id' => ['sometimes', 'string', 'regex:/\A[0-9]{1,18}\z/D']]);
        [$page, $limit] = [(int) ($input['page'] ?? 1), (int) ($input['per_page'] ?? 25)];
        $rows = DB::table('identity_audit_events')->where('scope', 'platform')
            ->when(isset($input['resource_id']), fn ($q) => $q->where('resource_id', $input['resource_id']))
            ->orderByDesc('id')->paginate($limit, ['id', 'actor_id', 'action', 'scope', 'resource_id', 'request_id', 'created_at', 'details'], 'page', $page);

        return ApiResponse::page($request, $rows, fn ($row) => [...(array) $row, 'details' => $row->details === null ? null : json_decode($row->details, true),
            'created_at' => Carbon::parse($row->created_at)->toISOString()]);
    }
}
