<?php

declare(strict_types=1);

namespace App\Modules\DialPolicy;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Quick-dial numbers shown on the softphone. A preset only fills the number: the normal consent and hours checks still run. */
final class DialPresetController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function index(DialPolicyRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = DB::table('dial_presets')->where('organization_id', $organization)->whereNull('archived_at')->orderBy('name')->paginate($request->integer('per_page', 25));

        return ApiResponse::page($request, $page, self::describe(...));
    }

    /** The active presets an agent can use. */
    public function mine(DialPolicyRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $rows = DB::table('dial_presets')->where('organization_id', $organization)->whereNull('archived_at')->where('active', true)->orderBy('name')->limit(50)->get();

        return ApiResponse::success($request, $rows->map(self::describe(...))->all());
    }

    public function store(DialPolicyRequest $request, int $organization): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'dial-preset.created', function () use ($request, $organization): array {
            $input = $request->validated();
            $id = DB::table('dial_presets')->insertGetId(['organization_id' => $organization, 'name' => trim($input['name']), 'number' => $input['number'],
                'active' => $input['active'] ?? true, 'created_at' => now(), 'updated_at' => now()]);

            return self::describe(DB::table('dial_presets')->find($id));
        });

        return ApiResponse::success($request, $data, 201);
    }

    public function update(DialPolicyRequest $request, int $organization, int $preset): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'dial-preset.updated', function () use ($request, $organization, $preset): array {
            $this->row($organization, $preset);
            $changes = $request->validated();
            if (isset($changes['name'])) {
                $changes['name'] = trim($changes['name']);
            }
            if ($changes !== []) {
                DB::table('dial_presets')->where('id', $preset)->update($changes + ['updated_at' => now()]);
            }

            return self::describe(DB::table('dial_presets')->find($preset));
        });

        return ApiResponse::success($request, $data);
    }

    public function destroy(DialPolicyRequest $request, int $organization, int $preset): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'dial-preset.archived', function () use ($organization, $preset): array {
            $this->row($organization, $preset);
            DB::table('dial_presets')->where('id', $preset)->update(['archived_at' => now(), 'updated_at' => now()]);

            return ['id' => $preset];
        });

        return ApiResponse::success($request, $data);
    }

    private function row(int $organization, int $preset): object
    {
        return DB::table('dial_presets')->where('organization_id', $organization)->where('id', $preset)->whereNull('archived_at')->lockForUpdate()->first()
            ?? throw new NotFoundHttpException();
    }

    private static function describe(object $row): array
    {
        return ['id' => (int) $row->id, 'name' => $row->name, 'number' => $row->number, 'active' => (bool) $row->active];
    }
}
