<?php

declare(strict_types=1);

namespace App\Modules\StateCallTimes;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Per-state calling windows. Outbound calls to a lead in a listed state are refused outside its window. */
final class StateCallTimeController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function index(StateCallTimeRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = DB::table('state_call_times')->where('organization_id', $organization)->whereNull('archived_at')
            ->orderBy('state')->paginate($request->integer('per_page', 25));

        return ApiResponse::page($request, $page, self::describe(...));
    }

    public function store(StateCallTimeRequest $request, int $organization): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'state-call-time.created', function () use ($request, $organization): array {
            $input = $request->validated();
            $id = DB::table('state_call_times')->insertGetId([
                'organization_id' => $organization, 'state' => strtoupper($input['state']), 'name' => trim($input['name']), 'zone' => $input['zone'],
                'opens' => $input['opens'], 'closes' => $input['closes'], 'days' => json_encode(array_values($input['days'])),
                'active' => $input['active'] ?? true, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return self::describe(DB::table('state_call_times')->find($id));
        });

        return ApiResponse::success($request, $data, 201);
    }

    public function update(StateCallTimeRequest $request, int $organization, int $rule): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'state-call-time.updated', function () use ($request, $organization, $rule): array {
            $row = $this->row($organization, $rule);
            $changes = $request->validated();
            if (isset($changes['state'])) {
                $changes['state'] = strtoupper($changes['state']);
            }
            if (isset($changes['days'])) {
                $changes['days'] = json_encode(array_values($changes['days']));
            }
            if (isset($changes['name'])) {
                $changes['name'] = trim($changes['name']);
            }
            $opens = $changes['opens'] ?? $row->opens;
            $closes = $changes['closes'] ?? $row->closes;
            abort_if($opens >= $closes, 422, 'Closing time must be after opening time.');
            if ($changes !== []) {
                DB::table('state_call_times')->where('id', $rule)->update($changes + ['updated_at' => now()]);
            }

            return self::describe(DB::table('state_call_times')->find($rule));
        });

        return ApiResponse::success($request, $data);
    }

    public function destroy(StateCallTimeRequest $request, int $organization, int $rule): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'state-call-time.archived', function () use ($organization, $rule): array {
            $this->row($organization, $rule);
            DB::table('state_call_times')->where('id', $rule)->update(['archived_at' => now(), 'updated_at' => now()]);

            return ['id' => $rule];
        });

        return ApiResponse::success($request, $data);
    }

    private function row(int $organization, int $rule): object
    {
        return DB::table('state_call_times')->where('organization_id', $organization)->where('id', $rule)->whereNull('archived_at')->lockForUpdate()->first()
            ?? throw new NotFoundHttpException();
    }

    private static function describe(object $row): array
    {
        return ['id' => (int) $row->id, 'state' => $row->state, 'name' => $row->name, 'zone' => $row->zone, 'opens' => $row->opens, 'closes' => $row->closes,
            'days' => json_decode($row->days, true), 'active' => (bool) $row->active];
    }
}
