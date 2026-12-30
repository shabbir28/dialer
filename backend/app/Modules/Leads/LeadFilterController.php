<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** VICIdial's Filters screens: a named set of lead conditions a campaign can use as its Lead Filter. */
final class LeadFilterController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function index(LeadFilterRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = $this->visible($request, $organization)->orderBy('f.code')->paginate($request->integer('per_page', 25), $this->columns());

        return ApiResponse::page($request, $page, fn ($row): array => $this->row($row));
    }

    public function show(LeadFilterRequest $request, int $organization, string $code): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $code)));
    }

    public function store(LeadFilterRequest $request, int $organization): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'filter.created', function () use ($request, $organization): array {
            $input = $request->validated();
            if (DB::table('lead_filters')->where('organization_id', $organization)->where('code', $input['code'])->exists()
                || in_array(strtoupper($input['code']), ['NONE', 'DISABLED'], true)) {
                throw ValidationException::withMessages(['code' => ['A filter with this ID already exists.']]);
            }
            $this->checkGroup($organization, $input['user_group_id'] ?? null);

            return ['id' => DB::table('lead_filters')->insertGetId($this->values($input) + ['code' => $input['code'], 'organization_id' => $organization, 'revision' => 1, 'created_at' => now()])];
        });

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $request->validated('code'))), 201);
    }

    public function update(LeadFilterRequest $request, int $organization, string $code): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'filter.updated', function () use ($request, $organization, $code): array {
            $filter = $this->find($request, $organization, $code);
            abort_unless((int) $filter->revision === $request->integer('expected_revision'), 409);
            $input = $request->validated();
            $this->checkGroup($organization, $input['user_group_id'] ?? null);
            DB::table('lead_filters')->where('id', $filter->id)->update($this->values($input) + ['revision' => $filter->revision + 1]);

            return ['id' => $filter->id];
        });

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $code)));
    }

    public function destroy(LeadFilterRequest $request, int $organization, string $code): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'filter.deleted', function () use ($request, $organization, $code): array {
            $filter = $this->find($request, $organization, $code);
            // VICIdial refuses to delete a filter a campaign still uses.
            $using = DB::table('campaigns as c')
                ->join('campaign_configuration_versions as v', fn ($join) => $join->on('v.registry_id', '=', 'c.id')->on('v.version', '=', 'c.current_version'))
                ->join('campaign_version_options as o', 'o.version_id', '=', 'v.id')
                ->where('c.organization_id', $organization)->whereNull('c.archived_at')
                ->where('o.options->vicidial->lead_filter_id', $filter->code)->exists();
            if ($using) {
                throw ValidationException::withMessages(['code' => ['A campaign still uses this filter. Change its Lead Filter first.']]);
            }
            DB::table('lead_filters')->where('id', $filter->id)->delete();

            return ['id' => $filter->id];
        });

        return ApiResponse::success($request, ['code' => $code]);
    }

    /** How many leads of one list the filter lets through. */
    public function preview(LeadFilterRequest $request, int $organization, string $code): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $filter = $this->find($request, $organization, $code);
        $list = LeadList::where('organization_id', $organization)->findOrFail($request->integer('list_id'));
        $campaign = \App\Modules\Workspace\ConfigurationRecord::where('organization_id', $organization)->where('kind', 'list-preferences')
            ->where('name', (string) $list->id)->value('fields->campaign_id');
        abort_unless(app(\App\Modules\Campaigns\CampaignAccess::class)->allows($request->user(), $organization, $campaign), 404);
        $condition = self::conditionFor($organization, $filter->code);
        if (($condition['sql'] ?? null) !== null) {
            $leads = DB::table('lead_records as r')->where('r.organization_id', $organization)->where('r.list_id', $list->id)->whereNull('r.deleted_at');
            $total = (clone $leads)->count();
            $matched = $leads->whereRaw($condition['sql'])->count();

            return ApiResponse::success($request, ['list_id' => $list->id, 'matched' => $matched, 'total' => $total]);
        }
        $matched = 0;
        $total = 0;
        $rules = json_decode((string) $filter->rules, true) ?: [];
        foreach (DB::table('lead_records')->where('organization_id', $organization)->where('list_id', $list->id)->whereNull('deleted_at')->select('attributes')->cursor() as $lead) {
            $total++;
            $matched += LeadFilterMatcher::matches(json_decode((string) $lead->attributes, true) ?: [], $rules) ? 1 : 0;
        }

        return ApiResponse::success($request, ['list_id' => $list->id, 'matched' => $matched, 'total' => $total]);
    }


    /** @return array<string, mixed> */
    private function values(array $input): array
    {
        $sql = trim((string) ($input['sql'] ?? ''));
        if ($sql !== '') {
            try {
                VicidialFilterSql::compile($sql);
            } catch (\InvalidArgumentException $problem) {
                throw ValidationException::withMessages(['sql' => [$problem->getMessage()]]);
            }
        } elseif (($input['rules'] ?? []) === []) {
            throw ValidationException::withMessages(['sql' => ['Write the filter SQL.']]);
        }

        return ['name' => $input['name'], 'comments' => $input['comments'] ?? null, 'user_group_id' => $input['user_group_id'] ?? null,
            'sql' => $sql === '' ? null : $sql, 'rules' => json_encode($sql === '' ? $input['rules'] : []), 'updated_at' => now()];
    }

    /**
     * A campaign's Lead Filter: its Filter SQL as a condition on lead_records as r, or (an older filter) its condition list.
     * Null for none ("NONE") or one that no longer exists. A Filter SQL that cannot be read lets no lead through.
     *
     * @return array{sql: ?string, rules: list<array{field: string, operator: string, values: list<string>}>}|null
     */
    public static function conditionFor(int $organization, string $code): ?array
    {
        $code = trim($code);
        if ($code === '' || strtoupper($code) === 'NONE') {
            return null;
        }
        $filter = DB::table('lead_filters')->where('organization_id', $organization)->where('code', $code)->first(['sql', 'rules']);
        if ($filter === null) {
            return null;
        }
        if (trim((string) $filter->sql) !== '') {
            try {
                return ['sql' => VicidialFilterSql::compile((string) $filter->sql)[0], 'rules' => []];
            } catch (\InvalidArgumentException) {
                return ['sql' => 'FALSE', 'rules' => []];
            }
        }

        return ['sql' => null, 'rules' => json_decode((string) $filter->rules, true) ?: []];
    }

    private function checkGroup(int $organization, ?int $group): void
    {
        if ($group !== null && ! DB::table('organization_teams')->where('organization_id', $organization)->where('id', $group)->exists()) {
            throw ValidationException::withMessages(['user_group_id' => ['Choose a user group of this workspace.']]);
        }
    }

    /** Filters of another Admin User Group are not visible to an Admin of this group (a Super Admin sees all). */
    private function visible(LeadFilterRequest $request, int $organization): Builder
    {
        $actor = $request->user();
        $query = DB::table('lead_filters as f')->leftJoin('organization_teams as t', 't.id', '=', 'f.user_group_id')->where('f.organization_id', $organization);
        if (! $actor->isSuperAdmin()) {
            $team = DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $actor->id)->value('team_id');
            $query->where(fn ($q) => $q->whereNull('f.user_group_id')->when($team !== null, fn ($w) => $w->orWhere('f.user_group_id', $team)));
        }

        return $query;
    }

    private function find(LeadFilterRequest $request, int $organization, string $code): object
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]{1,20}$/D', $code) === 1, 404);

        return $this->visible($request, $organization)->where('f.code', $code)->firstOrFail($this->columns());
    }

    /** @return list<string> */
    private function columns(): array
    {
        return ['f.id', 'f.code', 'f.name', 'f.comments', 'f.user_group_id', 't.name as user_group', 'f.rules', 'f.sql', 'f.revision', 'f.updated_at'];
    }

    private function row(object $f): array
    {
        return ['code' => $f->code, 'name' => $f->name, 'comments' => $f->comments, 'user_group_id' => $f->user_group_id === null ? null : (int) $f->user_group_id,
            'user_group' => $f->user_group, 'sql' => $f->sql, 'rules' => json_decode((string) $f->rules, true), 'revision' => (int) $f->revision,
            'updated_at' => \Carbon\CarbonImmutable::parse($f->updated_at)->toIso8601String()];
    }
}
