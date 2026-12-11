<?php

declare(strict_types=1);

namespace App\Modules\DialPolicy;

use App\Modules\Agents\SoftphoneDids;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class AreaCodeCallerIdController
{
    public function __construct(private readonly DirectoryAccess $access, private readonly AreaCodeCallerId $rules) {}

    public function index(DialPolicyRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = DB::table('areacode_caller_ids')->where('organization_id', $organization)->whereNull('archived_at')->orderBy('areacode')->paginate($request->integer('per_page', 25));

        return ApiResponse::page($request, $page, self::describe(...));
    }

    public function store(DialPolicyRequest $request, int $organization): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'areacode-cid.created', function () use ($request, $organization): array {
            $input = $request->validated();
            $id = DB::table('areacode_caller_ids')->insertGetId(['organization_id' => $organization, 'areacode' => $input['areacode'],
                'caller_id' => $this->owned($organization, $input['caller_id']), 'active' => $input['active'] ?? true, 'created_at' => now(), 'updated_at' => now()]);

            return self::describe(DB::table('areacode_caller_ids')->find($id));
        });

        return ApiResponse::success($request, $data, 201);
    }

    public function update(DialPolicyRequest $request, int $organization, int $rule): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'areacode-cid.updated', function () use ($request, $organization, $rule): array {
            $this->row($organization, $rule);
            $changes = $request->validated();
            if (isset($changes['caller_id'])) {
                $changes['caller_id'] = $this->owned($organization, $changes['caller_id']);
            }
            if ($changes !== []) {
                DB::table('areacode_caller_ids')->where('id', $rule)->update($changes + ['updated_at' => now()]);
            }

            return self::describe(DB::table('areacode_caller_ids')->find($rule));
        });

        return ApiResponse::success($request, $data);
    }

    public function destroy(DialPolicyRequest $request, int $organization, int $rule): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'areacode-cid.archived', function () use ($organization, $rule): array {
            $this->row($organization, $rule);
            DB::table('areacode_caller_ids')->where('id', $rule)->update(['archived_at' => now(), 'updated_at' => now()]);

            return ['id' => $rule];
        });

        return ApiResponse::success($request, $data);
    }

    private function owned(int $organization, string $number): string
    {
        $national = SoftphoneDids::national($number);
        if ($national === '' || ! in_array($national, $this->rules->owned($organization), true)) {
            throw ValidationException::withMessages(['caller_id' => ['Choose an approved inbound number of this workspace.']]);
        }

        return $national;
    }

    private function row(int $organization, int $rule): object
    {
        return DB::table('areacode_caller_ids')->where('organization_id', $organization)->where('id', $rule)->whereNull('archived_at')->lockForUpdate()->first()
            ?? throw new NotFoundHttpException();
    }

    private static function describe(object $row): array
    {
        return ['id' => (int) $row->id, 'areacode' => $row->areacode, 'caller_id' => $row->caller_id, 'active' => (bool) $row->active];
    }
}
