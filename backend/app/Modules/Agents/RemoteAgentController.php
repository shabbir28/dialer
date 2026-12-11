<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Campaigns\CampaignAccess;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * VICIdial's Remote Agents screens. One record is a block of logins, user_start to user_start + lines - 1, answered at an
 * external extension and working one campaign and some in-groups. Only the record is kept: nothing here places a call.
 */
final class RemoteAgentController
{
    public function __construct(private readonly DirectoryAccess $access, private readonly CampaignAccess $campaigns) {}

    public function index(RemoteAgentRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $page = $this->query($request, $organization)->orderBy('r.start_number')->paginate($request->integer('per_page', 25), $this->columns());

        return ApiResponse::page($request, $page, fn ($row): array => $this->row($row));
    }

    public function show(RemoteAgentRequest $request, int $organization, int $agent): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $agent)));
    }

    public function store(RemoteAgentRequest $request, int $organization): JsonResponse
    {
        $id = $this->access->change($request, $organization, 'manage', 'remote_agent.created', function () use ($request, $organization): array {
            $input = $request->validated();
            $this->check($request, $organization, $input, (int) $input['user_start'], null);

            return ['id' => DB::table('remote_agents')->insertGetId($this->values($input) + ['organization_id' => $organization, 'user_start' => $input['user_start'],
                'start_number' => (int) $input['user_start'], 'revision' => 1, 'created_at' => now()])];
        })['id'];

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $id)), 201);
    }

    public function update(RemoteAgentRequest $request, int $organization, int $agent): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'remote_agent.updated', function () use ($request, $organization, $agent): array {
            $row = $this->find($request, $organization, $agent);
            abort_unless((int) $row->revision === $request->integer('expected_revision'), 409);
            $input = $request->validated();
            $this->check($request, $organization, $input, (int) $row->start_number, (int) $row->id);
            DB::table('remote_agents')->where('id', $row->id)->update($this->values($input) + ['revision' => $row->revision + 1]);

            return ['id' => $row->id];
        });

        return ApiResponse::success($request, $this->row($this->find($request, $organization, $agent)));
    }

    public function destroy(RemoteAgentRequest $request, int $organization, int $agent): JsonResponse
    {
        $this->access->change($request, $organization, 'manage', 'remote_agent.deleted', function () use ($request, $organization, $agent): array {
            $row = $this->find($request, $organization, $agent);
            DB::table('remote_agents')->where('id', $row->id)->delete();

            return ['id' => $row->id];
        });

        return ApiResponse::success($request, ['id' => $agent]);
    }

    /** The logins may not overlap another block, the campaign must be one the actor can use and the in-groups must exist. */
    private function check(RemoteAgentRequest $request, int $organization, array $input, int $start, ?int $self): void
    {
        $end = $start + (int) $input['lines'] - 1;
        $clash = DB::table('remote_agents')->where('organization_id', $organization)->when($self !== null, fn ($q) => $q->where('id', '<>', $self))
            ->where('start_number', '<=', $end)->whereRaw('start_number + lines - 1 >= ?', [$start])->orderBy('start_number')->first(['user_start']);
        if ($clash !== null) {
            throw ValidationException::withMessages([$self === null ? 'user_start' : 'lines' => ['These logins overlap the remote agents starting at '.$clash->user_start.'.']]);
        }
        $campaign = $input['campaign_id'] ?? null;
        if ($campaign !== null && (! DB::table('campaigns')->where('organization_id', $organization)->where('id', $campaign)->whereNull('archived_at')->exists()
            || ! $this->campaigns->allows($request->user(), $organization, $campaign))) {
            throw ValidationException::withMessages(['campaign_id' => ['Choose an active campaign you can use.']]);
        }
        $groups = $input['groups'] ?? [];
        if ($groups !== [] && DB::table('inbound_groups')->where('organization_id', $organization)->whereIn('code', $groups)->count() !== count($groups)) {
            throw ValidationException::withMessages(['groups' => ['Every inbound group must exist.']]);
        }
    }

    /** @return array<string, mixed> */
    private function values(array $input): array
    {
        return ['lines' => $input['lines'], 'server' => $input['server'] ?? null, 'conf_exten' => $input['conf_exten'], 'extension_group' => $input['extension_group'] ?? 'NONE',
            'status' => $input['status'], 'campaign_id' => $input['campaign_id'] ?? null, 'on_hook_agent' => ($input['on_hook_agent'] ?? 'N') === 'Y',
            'on_hook_ring_time' => $input['on_hook_ring_time'] ?? 15, 'groups' => json_encode(array_values($input['groups'] ?? [])), 'updated_at' => now()];
    }

    private function query(RemoteAgentRequest $request, int $organization): \Illuminate\Database\Query\Builder
    {
        $query = DB::table('remote_agents as r')->leftJoin('campaigns as c', 'c.id', '=', 'r.campaign_id')->where('r.organization_id', $organization);
        $ids = $this->campaigns->ids($request->user(), $organization);
        if ($ids !== null) {
            $query->where(fn ($q) => $q->whereNull('r.campaign_id')->orWhereIn('r.campaign_id', $ids === [] ? [0] : $ids));
        }

        return $query;
    }

    private function find(RemoteAgentRequest $request, int $organization, int $agent): object
    {
        return $this->query($request, $organization)->where('r.id', $agent)->firstOrFail($this->columns());
    }

    /** @return list<string> */
    private function columns(): array
    {
        return ['r.id', 'r.user_start', 'r.start_number', 'r.lines', 'r.server', 'r.conf_exten', 'r.extension_group', 'r.status', 'r.campaign_id', 'c.code as campaign_code', 'c.name as campaign_name',
            'r.on_hook_agent', 'r.on_hook_ring_time', 'r.groups', 'r.revision', 'r.updated_at'];
    }

    private function row(object $r): array
    {
        $last = (int) $r->start_number + (int) $r->lines - 1;

        return ['id' => (int) $r->id, 'user_start' => $r->user_start, 'user_end' => str_pad((string) $last, strlen($r->user_start), '0', STR_PAD_LEFT), 'lines' => (int) $r->lines, 'server' => $r->server,
            'conf_exten' => $r->conf_exten, 'extension_group' => $r->extension_group, 'status' => $r->status, 'campaign_id' => $r->campaign_id === null ? null : (int) $r->campaign_id,
            'campaign' => $r->campaign_code === null ? null : $r->campaign_code.' - '.$r->campaign_name, 'on_hook_agent' => $r->on_hook_agent ? 'Y' : 'N',
            'on_hook_ring_time' => (int) $r->on_hook_ring_time, 'groups' => json_decode((string) $r->groups, true) ?: [], 'revision' => (int) $r->revision,
            'updated_at' => \Carbon\CarbonImmutable::parse($r->updated_at)->toIso8601String()];
    }
}
