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
        abort_unless($request->user()->hasPermission('identity.users.manage') || $request->user()->hasPermission('identity.users.manage_team') || $request->user()->hasPermission('identity.users.create_custom') || $request->user()->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION), 403);
        $others = fn (string $own): string => 'required_without_all:'.implode(',', array_diff(['name', 'role', 'level', 'receives_queue_calls', 'inbound_answer', 'email', 'password'], [$own]));
        $changes = IdentityInput::read($request, [
            'name' => [$others('name'), 'string', 'max:100'],
            'role' => [$others('role'), 'string', PlatformRole::CODE_PATTERN],
            'level' => [$others('level'), 'integer:strict', 'between:1,8'],
            'receives_queue_calls' => [$others('receives_queue_calls'), 'boolean:strict'],
            'inbound_answer' => [$others('inbound_answer'), 'string', 'in:direct,ring'],
            'email' => [$others('email'), 'string', 'max:254', 'email:rfc', 'ends_with:@goconnectivo.com'],
            'password' => ['bail', $others('password'), 'string', 'min:'.max(8, app(\App\Modules\SystemAdmin\PlatformSettings::class)->int('user_password_min_length')), function (string $key, string $value, $fail): void {
                if (strlen($value) > 72 || str_contains($value, "\0")) {
                    $fail('Use a password of up to 72 bytes without null characters.');
                }
            }],
        ]);

        return ApiResponse::success($request, $this->admin->change($request, $user, 'update', $changes)->summary());
    }

    /**
     * A Super Admin reads back the password an administrator set for a person. It asks for the Super Admin's own password first,
     * every attempt is limited and every successful read is written to the audit trail (never the password itself).
     */
    public function revealPassword(Request $request, int $user): JsonResponse
    {
        $input = IdentityInput::read($request, ['current_password' => ['required', 'string', 'max:72']]);
        $actor = $request->user();
        $target = User::query()->findOrFail($user);
        Gate::authorize('revealPassword', $target);
        if (! \Illuminate\Support\Facades\Hash::check($input['current_password'], (string) $actor->getAuthPassword())) {
            AuditTrail::record($request, 'identity.user.password.reveal_refused', 'platform', $user);
            throw \Illuminate\Validation\ValidationException::withMessages(['current_password' => ['That is not your password.']]);
        }
        AuditTrail::record($request, 'identity.user.password.revealed', 'platform', $user);
        $password = $target->rememberedPassword();

        return ApiResponse::success($request, ['stored' => $password !== null, 'password' => $password]);
    }

    /** Every visible account's remembered password at once, after the Super Admin types the shared viewing code. */
    public function revealPasswords(Request $request): JsonResponse
    {
        $input = IdentityInput::read($request, ['code' => ['required', 'string', 'max:72']]);
        $actor = $request->user();
        abort_unless($actor->active && $actor->isSuperAdmin(), 403);
        if (! PasswordViewingCode::isSet()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['code' => ['No viewing password has been set yet.']]);
        }
        if (! PasswordViewingCode::matches($input['code'])) {
            AuditTrail::record($request, 'identity.user.passwords.reveal_refused', 'platform', 0);
            throw \Illuminate\Validation\ValidationException::withMessages(['code' => ['That is not the viewing password.']]);
        }
        $passwords = [];
        User::query()->visibleInIdentityDirectory($actor)->whereNull('deleted_at')->limit(1000)->get()->each(function (User $user) use (&$passwords): void {
            $passwords[(string) $user->id] = $user->rememberedPassword();
        });
        AuditTrail::record($request, 'identity.user.passwords.revealed', 'platform', 0, ['count' => count($passwords)]);

        return ApiResponse::success($request, ['passwords' => (object) $passwords]);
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
