<?php

declare(strict_types=1);

namespace App\Modules\TimeClock;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Work schedules assigned to user groups. They describe expected hours; they do not lock anyone out. */
final class ShiftController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function index(TimeClockRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = DB::table('shifts')->where('organization_id', $organization)->whereNull('archived_at')
            ->orderBy('name')->orderBy('id')->paginate($request->integer('per_page', 25));
        $teams = DB::table('organization_teams')->where('organization_id', $organization)->pluck('name', 'id');

        return ApiResponse::page($request, $page, fn (object $row): array => self::describe($row, $teams->all()));
    }

    public function store(TimeClockRequest $request, int $organization): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'shift.created', function () use ($request, $organization): array {
            $input = $request->validated();
            $id = DB::table('shifts')->insertGetId([
                'organization_id' => $organization, 'name' => trim($input['name']), 'days' => json_encode(array_values($input['days'])),
                'starts' => $input['starts'], 'ends' => $input['ends'], 'zone' => $input['zone'],
                'team_ids' => json_encode(array_values($input['team_ids'] ?? [])), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return self::describe(DB::table('shifts')->find($id), $this->teamNames($organization));
        });

        return ApiResponse::success($request, $data, 201);
    }

    public function update(TimeClockRequest $request, int $organization, int $shift): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'shift.updated', function () use ($request, $organization, $shift): array {
            $row = $this->row($organization, $shift);
            $changes = [];
            foreach ($request->validated() as $key => $value) {
                $changes[$key] = match ($key) {
                    'name' => trim($value),
                    'days', 'team_ids' => json_encode(array_values($value)),
                    default => $value,
                };
            }
            $merged = array_merge((array) $row, $changes);
            if ($merged['starts'] === $merged['ends']) {
                abort(422, 'The shift must start and end at different times.');
            }
            DB::table('shifts')->where('id', $shift)->update($changes + ['updated_at' => now()]);

            return self::describe(DB::table('shifts')->find($shift), $this->teamNames($organization));
        });

        return ApiResponse::success($request, $data);
    }

    public function destroy(TimeClockRequest $request, int $organization, int $shift): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'shift.archived', function () use ($organization, $shift): array {
            $this->row($organization, $shift);
            DB::table('shifts')->where('id', $shift)->update(['archived_at' => now(), 'updated_at' => now()]);

            return ['id' => $shift];
        });

        return ApiResponse::success($request, $data);
    }

    private function row(int $organization, int $shift): object
    {
        return DB::table('shifts')->where('organization_id', $organization)->where('id', $shift)->whereNull('archived_at')->lockForUpdate()->first()
            ?? throw new NotFoundHttpException();
    }

    /** @return array<int, string> */
    private function teamNames(int $organization): array
    {
        return DB::table('organization_teams')->where('organization_id', $organization)->pluck('name', 'id')->all();
    }

    /** @param array<int, string> $teams */
    private static function describe(object $row, array $teams): array
    {
        $ids = array_map('intval', json_decode((string) $row->team_ids, true, flags: JSON_THROW_ON_ERROR));

        return [
            'id' => (int) $row->id, 'name' => $row->name,
            'days' => array_map('intval', json_decode((string) $row->days, true, flags: JSON_THROW_ON_ERROR)),
            'starts' => $row->starts, 'ends' => $row->ends, 'zone' => $row->zone,
            'team_ids' => $ids, 'teams' => array_values(array_filter(array_map(fn (int $id): ?string => $teams[$id] ?? null, $ids))),
        ];
    }
}
