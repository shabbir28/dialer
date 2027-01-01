<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** VICIdial's In-Groups screens: list, add, modify (settings and the agents who take the group's calls) and delete. */
final class InboundGroupController
{
    public function __construct(private readonly DirectoryAccess $access) {}

    public function catalog(InboundGroupRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, ['sections' => InboundGroupSettings::sections()]);
    }

    public function index(InboundGroupRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = $this->visible($request, $organization)->orderBy('g.code')->paginate($request->integer('per_page', 25), $this->columns());

        return ApiResponse::page($request, $page, fn ($row): array => $this->row($row));
    }

    public function show(InboundGroupRequest $request, int $organization, string $code): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $code), true));
    }

    public function store(InboundGroupRequest $request, int $organization): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'inbound_group.created', function () use ($request, $organization): array {
            $input = $request->validated();
            if (DB::table('inbound_groups')->where('organization_id', $organization)->where('code', $input['code'])->exists()) {
                throw ValidationException::withMessages(['code' => ['An in-group with this ID already exists.']]);
            }
            $this->checkGroup($organization, $input['user_group_id'] ?? null);
            $id = DB::table('inbound_groups')->insertGetId($this->values($input) + ['code' => $input['code'], 'organization_id' => $organization, 'revision' => 1, 'created_at' => now()]);
            $this->syncAgents($organization, $id, $input['agents'] ?? []);

            return ['id' => $id];
        });

        $this->routeCalls();

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $request->validated('code')), true), 201);
    }

    public function update(InboundGroupRequest $request, int $organization, string $code): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'inbound_group.updated', function () use ($request, $organization, $code): array {
            $group = $this->find($request, $organization, $code);
            abort_unless((int) $group->revision === $request->integer('expected_revision'), 409);
            $input = $request->validated();
            $this->checkGroup($organization, $input['user_group_id'] ?? null);
            DB::table('inbound_groups')->where('id', $group->id)->update($this->values($input) + ['revision' => $group->revision + 1]);
            if (array_key_exists('agents', $input)) {
                $this->syncAgents($organization, (int) $group->id, $input['agents']);
            }

            return ['id' => $group->id];
        });

        $this->routeCalls();

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $code), true));
    }

    public function destroy(InboundGroupRequest $request, int $organization, string $code): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'inbound_group.deleted', function () use ($request, $organization, $code): array {
            $group = $this->find($request, $organization, $code);
            DB::table('inbound_groups')->where('id', $group->id)->delete();

            return ['id' => $group->id];
        });

        $this->routeCalls();

        return ApiResponse::success($request, ['code' => $code]);
    }

    /** The in-group queues on the call server follow the saved in-groups and their agents (see InGroupQueues). */
    private function routeCalls(): void
    {
        if (config('dialer.softphone.queues_file') !== '') {
            app(\App\Modules\Agents\ExtensionRouting::class)->sync();
        }
    }

    /** @return array<string, mixed> */
    private function values(array $input): array
    {
        return ['name' => $input['name'], 'active' => $input['active'] === 'Y', 'user_group_id' => $input['user_group_id'] ?? null,
            'settings' => json_encode($input['settings'] ?? new \stdClass()), 'updated_at' => now()];
    }

    private function checkGroup(int $organization, ?int $group): void
    {
        if ($group !== null && ! DB::table('organization_teams')->where('organization_id', $organization)->where('id', $group)->exists()) {
            throw ValidationException::withMessages(['user_group_id' => ['Choose a user group of this workspace.']]);
        }
    }

    /** @param list<array{user_id: int, rank: int, grade: int}> $agents */
    private function syncAgents(int $organization, int $group, array $agents): void
    {
        $ids = array_column($agents, 'user_id');
        $members = DB::table('organization_memberships')->where('organization_id', $organization)->whereIn('user_id', $ids)->pluck('user_id')->all();
        if (count($members) !== count($ids)) {
            throw ValidationException::withMessages(['agents' => ['Every agent must be a member of this workspace.']]);
        }
        DB::table('inbound_group_agents')->where('inbound_group_id', $group)->delete();
        foreach ($agents as $agent) {
            DB::table('inbound_group_agents')->insert(['inbound_group_id' => $group, 'user_id' => $agent['user_id'], 'rank' => $agent['rank'], 'grade' => $agent['grade']]);
        }
    }

    /** In-groups of another Admin User Group are not visible to an Admin of this group (a Super Admin sees all). */
    private function visible(InboundGroupRequest $request, int $organization): Builder
    {
        $actor = $request->user();
        $query = DB::table('inbound_groups as g')->leftJoin('organization_teams as t', 't.id', '=', 'g.user_group_id')->where('g.organization_id', $organization);
        if (! $actor->isSuperAdmin()) {
            $team = DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $actor->id)->value('team_id');
            $query->where(fn ($q) => $q->whereNull('g.user_group_id')->when($team !== null, fn ($w) => $w->orWhere('g.user_group_id', $team)));
        }

        return $query;
    }

    private function find(InboundGroupRequest $request, int $organization, string $code): object
    {
        abort_unless(preg_match('/^[A-Za-z0-9_]{1,20}$/D', $code) === 1, 404);

        return $this->visible($request, $organization)->where('g.code', $code)->firstOrFail($this->columns());
    }

    /** @return list<string> */
    private function columns(): array
    {
        return ['g.id', 'g.code', 'g.name', 'g.active', 'g.user_group_id', 't.name as user_group', 'g.settings', 'g.revision', 'g.updated_at'];
    }

    private function row(object $g, bool $detail = false): array
    {
        $settings = InboundGroupSettings::resolve(json_decode((string) $g->settings, true) ?: []);
        $agents = DB::table('inbound_group_agents as a')->join('users as u', 'u.id', '=', 'a.user_id')->where('a.inbound_group_id', $g->id)->orderBy('u.name')
            ->get(['a.user_id', 'u.name', 'a.rank', 'a.grade']);
        $row = ['code' => $g->code, 'name' => $g->name, 'active' => $g->active ? 'Y' : 'N', 'user_group_id' => $g->user_group_id === null ? null : (int) $g->user_group_id,
            'user_group' => $g->user_group, 'priority' => $settings['queue_priority'], 'call_time' => $settings['call_time_id'], 'color' => $settings['group_color'],
            'agent_count' => $agents->count(), 'revision' => (int) $g->revision, 'updated_at' => \Carbon\CarbonImmutable::parse($g->updated_at)->toIso8601String()];

        return $detail ? $row + ['settings' => $settings, 'agents' => $agents->map(fn ($a): array => ['user_id' => (int) $a->user_id, 'name' => $a->name, 'rank' => (int) $a->rank, 'grade' => (int) $a->grade])->all()] : $row;
    }
}
