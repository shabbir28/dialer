<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Reports\VicidialReports;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The VICIdial Modify User Group screen for a team: its settings, allowed campaigns and reports, and the groups it may see. */
final class GroupVicidialController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function show(GroupVicidialRequest $request, int $organization, int $team): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $this->team($organization, $team);

        return ApiResponse::success($request, $this->payload($organization, $team));
    }

    public function update(GroupVicidialRequest $request, int $organization, int $team): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'team.vicidial.updated', function () use ($request, $organization, $team): array {
            $this->team($organization, $team);
            $record = GroupVicidial::record($organization, $team);
            abort_unless(($record?->version ?? 0) === $request->integer('expected_version'), 409);
            $lists = $request->validated('lists') ?? [];
            $this->checkReferences($organization, $team, $lists);
            $fields = $record?->fields ?? [];
            foreach ($request->validated('settings') ?? [] as $key => $value) {
                $fields[$key] = (string) $value;
            }
            foreach ($lists as $key => $values) {
                $fields[$key] = array_values($values);
            }
            $record ??= new ConfigurationRecord();
            $record->organization_id = $organization;
            $record->kind = 'user-group-vicidial';
            $record->name = (string) $team;
            $record->fields = $fields;
            $record->version = ($record->version ?? 0) + 1;
            $record->save();

            return ['id' => $team];
        });

        return ApiResponse::success($request, $this->payload($organization, $team));
    }

    private function payload(int $organization, int $team): array
    {
        $members = DB::table('organization_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.organization_id', $organization)->where('m.team_id', $team)->selectRaw('count(*)::integer as users, count(*) filter (where u.active)::integer as active')->first();

        return ['sections' => GroupVicidial::sections(), 'reports' => array_map(fn (array $r): string => $r[0], VicidialReports::REPORTS),
            'users' => (int) $members->users, 'active_users' => (int) $members->active] + GroupVicidial::view($organization, $team);
    }

    private function team(int $organization, int $team): void
    {
        DB::table('organization_teams')->where('organization_id', $organization)->where('id', $team)->firstOrFail(['id']);
    }

    /** @param array<string, list<int|string>> $lists */
    private function checkReferences(int $organization, int $team, array $lists): void
    {
        $shifts = $lists['shifts'] ?? [];
        if ($shifts !== [] && DB::table('admin_records')->where('organization_id', $organization)->where('kind', 'shift')->whereIn('code', $shifts)->count() !== count($shifts)) {
            throw ValidationException::withMessages(['lists.shifts' => ['Choose shifts of this workspace.']]);
        }
        foreach ([['campaigns', 'campaigns', 'archived_at'], ['agent_status_viewable_groups', 'organization_teams', null], ['admin_viewable_groups', 'organization_teams', null]] as [$key, $table, $archived]) {
            $ids = $lists[$key] ?? [];
            if ($ids === []) {
                continue;
            }
            $count = DB::table($table)->where('organization_id', $organization)->whereIn('id', $ids)->when($archived !== null, fn ($q) => $q->whereNull($archived))->count();
            if ($count !== count($ids)) {
                throw ValidationException::withMessages(['lists.'.$key => ['Choose current records of this workspace.']]);
            }
        }
    }
}
