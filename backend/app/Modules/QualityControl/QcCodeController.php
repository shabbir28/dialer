<?php

declare(strict_types=1);

namespace App\Modules\QualityControl;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Standard review outcomes ("QC codes") an approver picks when a QA review is signed off. */
final class QcCodeController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function index(QualityControlRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = DB::table('qc_codes')->where('organization_id', $organization)->whereNull('archived_at')
            ->orderBy('code')->orderBy('id')->paginate($request->integer('per_page', 25));

        return ApiResponse::page($request, $page, self::describe(...));
    }

    public function store(QualityControlRequest $request, int $organization): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'qc.code.created', function () use ($request, $organization): array {
            $input = $request->validated();
            $id = DB::table('qc_codes')->insertGetId(['organization_id' => $organization, 'code' => strtoupper($input['code']),
                'name' => trim($input['name']), 'outcome' => $input['outcome'], 'created_at' => now(), 'updated_at' => now()]);

            return self::describe(DB::table('qc_codes')->find($id));
        });

        return ApiResponse::success($request, $data, 201);
    }

    public function update(QualityControlRequest $request, int $organization, int $code): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'qc.code.updated', function () use ($request, $organization, $code): array {
            $this->row($organization, $code);
            $changes = $request->validated();
            if (isset($changes['code'])) {
                $changes['code'] = strtoupper($changes['code']);
            }
            if (isset($changes['name'])) {
                $changes['name'] = trim($changes['name']);
            }
            if ($changes !== []) {
                DB::table('qc_codes')->where('id', $code)->update($changes + ['updated_at' => now()]);
            }

            return self::describe(DB::table('qc_codes')->find($code));
        });

        return ApiResponse::success($request, $data);
    }

    public function destroy(QualityControlRequest $request, int $organization, int $code): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'qc.code.archived', function () use ($organization, $code): array {
            $this->row($organization, $code);
            if (DB::table('qa_reviews')->where('organization_id', $organization)->where('qc_code_id', $code)
                ->whereIn('state', ['approved', 'disputed'])->exists()) {
                throw new ConflictHttpException('This code is used by a review that is still open.');
            }
            DB::table('qc_codes')->where('id', $code)->update(['archived_at' => now(), 'updated_at' => now()]);

            return ['id' => $code];
        });

        return ApiResponse::success($request, $data);
    }

    private function row(int $organization, int $code): object
    {
        return DB::table('qc_codes')->where('organization_id', $organization)->where('id', $code)->whereNull('archived_at')->lockForUpdate()->first()
            ?? throw new NotFoundHttpException();
    }

    private static function describe(object $row): array
    {
        return ['id' => (int) $row->id, 'code' => $row->code, 'name' => $row->name, 'outcome' => $row->outcome];
    }
}
