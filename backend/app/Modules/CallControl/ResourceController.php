<?php

declare(strict_types=1);

namespace App\Modules\CallControl;

use App\Modules\Calls\CallRecord;
use App\Modules\Campaigns\Campaign;
use App\Modules\Carriers\CarrierAsset;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Inbound\ConferenceAccess;
use App\Modules\Inbound\FlowGraph;
use App\Modules\Leads\LeadList;
use App\Modules\Leads\LeadRecord;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Workspace\ConfigurationRecord;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Single-record reads and the queue, IVR and lookup operations that the reference service publishes. */
final class ResourceController
{
    private const DESTINATION = ['id', 'organization_id', 'code', 'name', 'kind', 'status'];

    public function __construct(
        private readonly DirectoryAccess $access,
        private readonly ConferenceAccess $conferences,
        private readonly FlowGraph $graph,
    ) {}

    public function liveChannels(CallControlRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $channels = DB::table('call_legs as l')->join('call_records as c', 'c.id', '=', 'l.call_id')
            ->where('c.organization_id', $organization)->where('c.state', 'active')->whereNull('l.ended_at')
            ->orderBy('c.id')->orderBy('l.leg_ref')->limit(500)
            ->get(['c.id as call_id', 'c.correlation_id', 'l.leg_ref', 'l.state', 'l.started_at', 'l.answered_at'])
            ->map(fn (object $row): array => [
                'call_id' => $row->call_id, 'correlation_id' => $row->correlation_id, 'leg_ref' => $row->leg_ref, 'state' => $row->state,
                'started_at' => $this->time($row->started_at), 'answered_at' => $this->time($row->answered_at), 'source' => 'synthetic',
            ])->all();

        return ApiResponse::success($request, $channels);
    }

    public function campaign(CallControlRequest $request, int $organization, int $record): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, Campaign::where('organization_id', $organization)->findOrFail($record)->toArray());
    }

    public function list(CallControlRequest $request, int $organization, int $list): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $row = LeadList::where('organization_id', $organization)->findOrFail($list);

        return ApiResponse::success($request, [...$row->toArray(), 'leads' => LeadRecord::where('list_id', $row->id)->count()]);
    }

    public function extension(CallControlRequest $request, int $organization, int $record): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, CarrierAsset::where('organization_id', $organization)->where('kind', 'endpoint')->findOrFail($record)->toArray());
    }

    public function queue(CallControlRequest $request, int $organization, int $record): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->queueView($organization, $this->queueRow($organization, $record)));
    }

    public function updateQueue(CallControlRequest $request, int $organization, int $record): JsonResponse
    {
        $input = $request->validated();
        if ($input === []) {
            throw ValidationException::withMessages(['name' => ['Supply a name or a code.']]);
        }
        $result = $this->access->change($request, $organization, 'manage', 'call_control.queue.updated', function () use ($organization, $record, $input): array {
            $row = $this->queueRow($organization, $record);
            if (isset($input['code']) && DB::table('inbound_destinations')->where('organization_id', $organization)->where('code', $input['code'])->where('id', '<>', $record)->exists()) {
                throw ValidationException::withMessages(['code' => ['Another destination already uses this code.']]);
            }
            DB::table('inbound_destinations')->where('id', $row->id)->update($input);

            return $this->queueView($organization, $this->queueRow($organization, $record));
        });

        return ApiResponse::success($request, $result);
    }

    public function destroyQueue(CallControlRequest $request, int $organization, int $record): JsonResponse
    {
        $result = $this->access->change($request, $organization, 'manage', 'call_control.queue.deleted', function () use ($organization, $record): array {
            $row = $this->queueRow($organization, $record);
            $used = DB::table('inbound_flows')->where('organization_id', $organization)
                ->whereRaw('graph::text like ?', ['%"destination_id":'.$row->id.'%'])->exists();
            if ($used) {
                throw ValidationException::withMessages(['queue' => ['Remove this queue from IVR menus before deleting it.']]);
            }
            ConfigurationRecord::where('organization_id', $organization)->where('kind', 'queue-preferences')->where('name', (string) $row->id)->delete();
            DB::table('inbound_destinations')->where('id', $row->id)->delete();

            return ['id' => $row->id, 'deleted' => true];
        });

        return ApiResponse::success($request, $result);
    }

    public function queueWaiting(CallControlRequest $request, int $organization, int $record): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $queue = $this->queueRow($organization, $record);
        $callers = CallRecord::where('organization_id', $organization)->where('queue_code', $queue->code)->where('state', 'active')
            ->orderBy('started_at')->orderBy('id')->limit(200)->get()
            ->map(fn (CallRecord $call): array => $call->summary() + ['queue_code' => $queue->code])->all();

        return ApiResponse::success($request, $callers);
    }

    public function queueMembers(CallControlRequest $request, int $organization, int $record): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $this->queueRow($organization, $record);

        return ApiResponse::success($request, $this->members($organization, $record));
    }

    public function replaceQueueMembers(CallControlRequest $request, int $organization, int $record): JsonResponse
    {
        $ids = array_map('intval', $request->validated('agent_ids'));
        $result = $this->access->change($request, $organization, 'manage', 'call_control.queue.members_replaced', function () use ($organization, $record, $ids): array {
            $this->queueRow($organization, $record);
            if (DB::table('organization_memberships')->where('organization_id', $organization)->whereIn('user_id', $ids)->count() !== count($ids)) {
                throw ValidationException::withMessages(['agent_ids' => ['Choose members of this organization.']]);
            }
            $row = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'queue-preferences')->where('name', (string) $record)->first()
                ?? new ConfigurationRecord(['name' => (string) $record, 'fields' => []]);
            $row->organization_id = $organization;
            $row->kind = 'queue-preferences';
            $row->version = ($row->version ?? 0) + 1;
            $row->fields = [...($row->fields ?? []), 'agent_ids' => $ids];
            $row->save();

            return ['id' => $record, 'members' => $this->members($organization, $record)];
        });

        return ApiResponse::success($request, $result);
    }

    public function conference(CallControlRequest $request, int $organization, int $record): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $room = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'conferences')->findOrFail($record);
        $view = $this->conferences->records($organization, new LengthAwarePaginator([$room], 1, 1))->items()[0];

        return ApiResponse::success($request, $view);
    }

    public function conferenceMembers(CallControlRequest $request, int $organization, int $record): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        ConfigurationRecord::where('organization_id', $organization)->where('kind', 'conferences')->findOrFail($record);

        // No provider is connected, so no live participants are observed.
        return ApiResponse::success($request, []);
    }

    public function ivr(CallControlRequest $request, int $organization, int $flow): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->flowView($this->flowRow($organization, $flow)));
    }

    public function destroyIvr(CallControlRequest $request, int $organization, int $flow): JsonResponse
    {
        $result = $this->access->change($request, $organization, 'manage', 'call_control.ivr.deleted', function () use ($organization, $flow): array {
            $row = $this->flowRow($organization, $flow);
            DB::table('inbound_flows')->where('id', $row->id)->delete();

            return ['id' => $row->id, 'deleted' => true];
        });

        return ApiResponse::success($request, $result);
    }

    public function ivrActions(CallControlRequest $request, int $organization, int $flow): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $graph = json_decode($this->flowRow($organization, $flow)->graph, true, flags: JSON_THROW_ON_ERROR);

        return ApiResponse::success($request, $this->entryActions($graph));
    }

    public function replaceIvrActions(CallControlRequest $request, int $organization, int $flow): JsonResponse
    {
        $input = $request->validated();
        $result = $this->access->change($request, $organization, 'manage', 'call_control.ivr.actions_replaced', function () use ($organization, $flow, $input): array {
            $row = $this->flowRow($organization, $flow);
            $graph = json_decode($row->graph, true, flags: JSON_THROW_ON_ERROR);
            $entry = null;
            foreach ($graph['nodes'] as $index => $node) {
                if ($node['key'] === $graph['entry'] && $node['type'] === 'menu') {
                    $entry = $index;
                }
            }
            if ($entry === null) {
                throw ValidationException::withMessages(['actions' => ['This IVR menu does not start with a keypad menu.']]);
            }
            $graph['nodes'][$entry]['choices'] = array_map(static fn (array $action): array => ['digit' => $action['digit'], 'to' => $action['to']], $input['actions']);
            if (! empty($input['fallback'])) {
                $graph['nodes'][$entry]['fallback'] = $input['fallback'];
            }
            $this->graph->validate($organization, $graph);
            DB::table('inbound_flows')->where('id', $row->id)->update(['graph' => json_encode($graph, JSON_THROW_ON_ERROR), 'version' => $row->version + 1]);

            return ['id' => $row->id, 'version' => $row->version + 1] + $this->entryActions($graph);
        });

        return ApiResponse::success($request, $result);
    }

    public function lookupLeads(CallControlRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $numbers = $request->validated('phone_numbers');
        $rows = LeadRecord::where('organization_id', $organization)
            ->whereIn('list_id', LeadList::select('id')->where('organization_id', $organization))
            ->whereIn(DB::raw("attributes->>'phone_number'"), $numbers)->orderBy('id')->limit(500)->get();
        $found = [];
        foreach ($rows as $row) {
            $found[(string) $row->attributes->phone_number][] = $row->toArray();
        }

        return ApiResponse::success($request, [
            'matches' => array_map(static fn (string $number): array => ['phone_number' => $number, 'leads' => $found[$number]], array_keys($found)),
            'not_found' => array_values(array_diff($numbers, array_keys($found))),
        ]);
    }

    private function queueRow(int $organization, int $id): object
    {
        return DB::table('inbound_destinations')->where('organization_id', $organization)->where('kind', 'queue')->where('id', $id)->firstOrFail(self::DESTINATION);
    }

    private function queueView(int $organization, object $row): array
    {
        $settings = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'queue-preferences')->where('name', (string) $row->id)->first();

        return [...(array) $row, 'settings' => (object) ($settings?->fields ?? [])];
    }

    private function members(int $organization, int $queue): array
    {
        $ids = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'queue-preferences')->where('name', (string) $queue)->first()?->fields['agent_ids'] ?? [];

        return DB::table('organization_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.organization_id', $organization)->whereIn('u.id', $ids)->orderBy('u.name')->orderBy('u.id')
            ->get(['u.id', 'u.name', 'm.role'])->map(fn (object $row): array => (array) $row)->all();
    }

    private function flowRow(int $organization, int $id): object
    {
        return DB::table('inbound_flows')->where('organization_id', $organization)->where('id', $id)->firstOrFail();
    }

    private function flowView(object $row): array
    {
        return ['id' => $row->id, 'organization_id' => $row->organization_id, 'name' => $row->name, 'did_id' => $row->did_id,
            'version' => $row->version, 'graph' => json_decode($row->graph, true, flags: JSON_THROW_ON_ERROR)];
    }

    private function entryActions(array $graph): array
    {
        foreach ($graph['nodes'] as $node) {
            if ($node['key'] === $graph['entry'] && $node['type'] === 'menu') {
                return ['menu' => $node['key'], 'actions' => $node['choices'], 'fallback' => $node['fallback']];
            }
        }

        return ['menu' => null, 'actions' => [], 'fallback' => null];
    }

    private function time(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value)->utc()->toISOString();
    }
}
