<?php

declare(strict_types=1);

namespace App\Modules\DialPolicy;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class LeadRecycleRuleController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function index(DialPolicyRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = DB::table('lead_recycle_rules')->where('organization_id', $organization)->whereNull('archived_at')->orderBy('status')->paginate($request->integer('per_page', 25));

        return ApiResponse::page($request, $page, self::describe(...));
    }

    public function store(DialPolicyRequest $request, int $organization): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'lead-recycle.created', function () use ($request, $organization): array {
            $input = $request->validated();
            $id = DB::table('lead_recycle_rules')->insertGetId(['organization_id' => $organization, 'status' => $input['status'], 'delay_minutes' => $input['delay_minutes'],
                'max_attempts' => $input['max_attempts'], 'active' => $input['active'] ?? true, 'created_at' => now(), 'updated_at' => now()]);

            return self::describe(DB::table('lead_recycle_rules')->find($id));
        });

        return ApiResponse::success($request, $data, 201);
    }

    public function update(DialPolicyRequest $request, int $organization, int $rule): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'lead-recycle.updated', function () use ($request, $organization, $rule): array {
            $this->row($organization, $rule);
            $changes = $request->validated();
            if ($changes !== []) {
                DB::table('lead_recycle_rules')->where('id', $rule)->update($changes + ['updated_at' => now()]);
            }

            return self::describe(DB::table('lead_recycle_rules')->find($rule));
        });

        return ApiResponse::success($request, $data);
    }

    public function destroy(DialPolicyRequest $request, int $organization, int $rule): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'lead-recycle.archived', function () use ($organization, $rule): array {
            $this->row($organization, $rule);
            DB::table('lead_recycle_rules')->where('id', $rule)->update(['archived_at' => now(), 'updated_at' => now()]);

            return ['id' => $rule];
        });

        return ApiResponse::success($request, $data);
    }

    private function row(int $organization, int $rule): object
    {
        return DB::table('lead_recycle_rules')->where('organization_id', $organization)->where('id', $rule)->whereNull('archived_at')->lockForUpdate()->first()
            ?? throw new NotFoundHttpException();
    }

    private static function describe(object $row): array
    {
        return ['id' => (int) $row->id, 'status' => $row->status, 'delay_minutes' => (int) $row->delay_minutes, 'max_attempts' => (int) $row->max_attempts, 'active' => (bool) $row->active];
    }
}
