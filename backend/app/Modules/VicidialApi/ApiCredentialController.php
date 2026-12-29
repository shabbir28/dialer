<?php

declare(strict_types=1);

namespace App\Modules\VicidialApi;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Management of the API users that sign in to the Agent and Non-Agent APIs. The password is shown once, when it is created or reset. */
final class ApiCredentialController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    private static function summary(ApiCredential $c): array
    {
        return ['id' => $c->id, 'username' => $c->username, 'description' => $c->description, 'user_level' => $c->user_level, 'permissions' => $c->permissions,
            'allowed_ips' => $c->allowed_ips, 'active' => $c->active, 'last_used_at' => $c->last_used_at?->toIso8601String(), 'created_at' => $c->created_at?->toIso8601String()];
    }

    private function rules(bool $creating): array
    {
        return [
            'username' => [$creating ? 'required' : 'prohibited', 'string', 'regex:/^[A-Za-z0-9_.-]{2,20}$/', Rule::unique('api_credentials', 'username')],
            'password' => ['sometimes', 'string', 'min:8', 'max:72'],
            'description' => ['sometimes', 'nullable', 'string', 'max:120'],
            'user_level' => ['sometimes', 'integer', 'between:1,9'],
            'permissions' => ['sometimes', 'array', 'max:20'],
            'permissions.*' => ['string', Rule::in(ApiCredential::PERMISSIONS)],
            'allowed_ips' => ['sometimes', 'array', 'max:50'],
            'allowed_ips.*' => ['ip'],
            'active' => ['sometimes', 'boolean'],
            'reset_password' => ['sometimes', 'boolean'],
        ];
    }

    public function index(Request $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, ApiCredential::query()->where('organization_id', $organization)->orderBy('id')->get()->map(fn (ApiCredential $c): array => self::summary($c))->all());
    }

    public function store(Request $request, int $organization): JsonResponse
    {
        $data = Validator::make($request->all(), $this->rules(true))->validate();
        $result = $this->access->change($request, $organization, 'own', 'vicidial_api.user.created', function () use ($data, $organization, $request): array {
            $password = $data['password'] ?? bin2hex(random_bytes(10));
            $credential = ApiCredential::create(['organization_id' => $organization, 'username' => $data['username'], 'password_hash' => Hash::make($password),
                'description' => $data['description'] ?? null, 'user_level' => $data['user_level'] ?? 7, 'permissions' => array_values(array_unique($data['permissions'] ?? ['api_access', 'view_reports'])),
                'allowed_ips' => $data['allowed_ips'] ?? [], 'active' => $data['active'] ?? true, 'created_by' => $request->user()->id]);

            return self::summary($credential) + ['password' => $password];
        });

        return ApiResponse::success($request, $result, 201);
    }

    public function update(Request $request, int $organization, int $credential): JsonResponse
    {
        $data = Validator::make($request->all(), $this->rules(false))->validate();
        $result = $this->access->change($request, $organization, 'own', 'vicidial_api.user.updated', function () use ($data, $organization, $credential): array {
            $row = ApiCredential::query()->where('organization_id', $organization)->lockForUpdate()->findOrFail($credential);
            $changes = array_intersect_key($data, array_flip(['description', 'user_level', 'permissions', 'allowed_ips', 'active']));
            $password = null;
            if (isset($data['password'])) {
                $password = $data['password'];
            } elseif (($data['reset_password'] ?? false) === true) {
                $password = bin2hex(random_bytes(10));
            }
            if ($password !== null) {
                $changes['password_hash'] = Hash::make($password);
            }
            $row->update($changes);

            return self::summary($row) + ($password !== null && ! isset($data['password']) ? ['password' => $password] : []);
        });

        return ApiResponse::success($request, $result);
    }

    public function destroy(Request $request, int $organization, int $credential): JsonResponse
    {
        $result = $this->access->change($request, $organization, 'own', 'vicidial_api.user.deleted', function () use ($organization, $credential): array {
            ApiCredential::query()->where('organization_id', $organization)->findOrFail($credential)->delete();

            return ['id' => $credential, 'deleted' => true];
        });

        return ApiResponse::success($request, $result);
    }
}
