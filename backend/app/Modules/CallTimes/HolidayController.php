<?php

declare(strict_types=1);

namespace App\Modules\CallTimes;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** VICIdial's Holidays screens: a date on which a call time uses the holiday's hours instead. */
final class HolidayController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function index(HolidayRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = $this->visible($request, $organization)->orderBy('h.holiday_date')->orderBy('h.code')->paginate($request->integer('per_page', 50), $this->columns());

        return ApiResponse::page($request, $page, fn ($row): array => $this->row($row));
    }

    public function show(HolidayRequest $request, int $organization, string $code): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $code)));
    }

    public function store(HolidayRequest $request, int $organization): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'holiday.created', function () use ($request, $organization): array {
            $input = $request->validated();
            if (DB::table('call_time_holidays')->where('organization_id', $organization)->where('code', $input['code'])->exists()) {
                throw ValidationException::withMessages(['code' => ['A holiday with this ID already exists.']]);
            }
            $this->checkGroup($organization, $input['user_group_id'] ?? null);

            return ['id' => DB::table('call_time_holidays')->insertGetId($this->values($input) + ['organization_id' => $organization, 'code' => $input['code'], 'revision' => 1, 'created_at' => now()])];
        });

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $request->validated('code'))), 201);
    }

    public function update(HolidayRequest $request, int $organization, string $code): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'holiday.updated', function () use ($request, $organization, $code): array {
            $row = $this->find($request, $organization, $code);
            abort_unless((int) $row->revision === $request->integer('expected_revision'), 409);
            $input = $request->validated();
            $this->checkGroup($organization, $input['user_group_id'] ?? null);
            DB::table('call_time_holidays')->where('id', $row->id)->update($this->values($input) + ['revision' => $row->revision + 1]);

            return ['id' => $row->id];
        });

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $code)));
    }

    public function destroy(HolidayRequest $request, int $organization, string $code): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'holiday.deleted', function () use ($request, $organization, $code): array {
            $row = $this->find($request, $organization, $code);
            foreach (DB::table('call_times')->where('organization_id', $organization)->pluck('holiday_rules') as $rules) {
                if (in_array($code, json_decode((string) $rules, true) ?: [], true)) {
                    throw ValidationException::withMessages(['code' => ['A call time still uses this holiday. Remove the rule first.']]);
                }
            }
            DB::table('call_time_holidays')->where('id', $row->id)->delete();

            return ['id' => $row->id];
        });

        return ApiResponse::success($request, ['code' => $code]);
    }

    /** @return array<string, mixed> */
    private function values(array $input): array
    {
        return ['name' => $input['name'], 'comments' => $input['comments'] ?? null, 'holiday_date' => $input['holiday_date'], 'status' => $input['status'],
            'start_time' => $input['start_time'], 'stop_time' => $input['stop_time'], 'afterhours' => $input['afterhours'] ?? null, 'user_group_id' => $input['user_group_id'] ?? null, 'updated_at' => now()];
    }

    private function checkGroup(int $organization, ?int $group): void
    {
        if ($group !== null && ! DB::table('organization_teams')->where('organization_id', $organization)->where('id', $group)->exists()) {
            throw ValidationException::withMessages(['user_group_id' => ['Choose a user group of this workspace.']]);
        }
    }

    private function visible(HolidayRequest $request, int $organization): Builder
    {
        $actor = $request->user();
        $query = DB::table('call_time_holidays as h')->leftJoin('organization_teams as t', 't.id', '=', 'h.user_group_id')->where('h.organization_id', $organization);
        if (! $actor->isSuperAdmin()) {
            $team = DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $actor->id)->value('team_id');
            $query->where(fn ($q) => $q->whereNull('h.user_group_id')->when($team !== null, fn ($w) => $w->orWhere('h.user_group_id', $team)));
        }

        return $query;
    }

    private function find(HolidayRequest $request, int $organization, string $code): object
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]{1,30}$/D', $code) === 1, 404);

        return $this->visible($request, $organization)->where('h.code', $code)->firstOrFail($this->columns());
    }

    /** @return list<string> */
    private function columns(): array
    {
        return ['h.id', 'h.code', 'h.name', 'h.comments', 'h.holiday_date', 'h.status', 'h.start_time', 'h.stop_time', 'h.afterhours', 'h.user_group_id', 't.name as user_group', 'h.revision', 'h.updated_at'];
    }

    private function row(object $h): array
    {
        return ['code' => $h->code, 'name' => $h->name, 'comments' => $h->comments, 'holiday_date' => substr((string) $h->holiday_date, 0, 10), 'status' => $h->status,
            'start_time' => (int) $h->start_time, 'stop_time' => (int) $h->stop_time, 'afterhours' => $h->afterhours, 'user_group_id' => $h->user_group_id === null ? null : (int) $h->user_group_id,
            'user_group' => $h->user_group, 'revision' => (int) $h->revision, 'updated_at' => \Carbon\CarbonImmutable::parse($h->updated_at)->toIso8601String()];
    }
}
