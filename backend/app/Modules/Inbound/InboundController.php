<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

use App\Modules\Calls\CallRecord;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Workspace\ResourcePreferences;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class InboundController
{
    private const DESTINATION = ["id", "organization_id", "name", "code", "kind", "status"];

    public function __construct(
        private readonly DirectoryAccess $access,
        private readonly FlowGraph $graph,
        private readonly ResourcePreferences $preferences,
    ) {}

    public function destinations(InboundRequest $r, int $organization): JsonResponse
    {
        DirectoryAccess::scope($r->user(), $organization);
        $rows = DB::table("inbound_destinations")
            ->where("organization_id", $organization)
            ->when($r->routeIs('key.queues.index'), fn ($query) => $query->where('kind', 'queue'))
            ->orderBy("name")
            ->orderBy("id")
            ->paginate($r->integer("per_page", 25), self::DESTINATION);
        if (!$r->boolean('with_settings')) {
            return ApiResponse::page($r, $rows);
        }
        $preferences = ConfigurationRecord::where('organization_id', $organization)
            ->whereIn('kind', ['did-preferences','queue-preferences'])
            ->whereIn('name', $rows->getCollection()->pluck('id')->map(strval(...)))
            ->get()->keyBy(fn (ConfigurationRecord $record) => $record->kind.':'.$record->name);
        return ApiResponse::page($r, $rows, fn ($row) => [
            ...(array) $row,
            'settings' => (object) ResourcePreferences::publicFields($preferences->get($row->kind.'-preferences:'.$row->id)?->fields ?? []),
        ]);
    }

    public function numberRoutingOptions(InboundRequest $request, int $organization, NumberConfiguration $numbers): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        return ApiResponse::success($request, $numbers->options($request->user(), $organization));
    }

    public function register(InboundRequest $r, int $organization): JsonResponse
    {
        $output = $this->access->change(
            $r,
            $organization,
            "manage",
            "inbound.destination_registered",
            function () use ($r, $organization): array {
                $id = DB::table("inbound_destinations")->insertGetId([
                    "organization_id" => $organization,
                    ...$r->safe()->only(['name','code','kind']),
                ]);
                if ($r->has('settings')) {
                    $this->preferences->save($r->user(), $organization, $r->validated('kind'), $id, 0, $r->validated('settings'));
                }
                return (array) DB::table("inbound_destinations")->where("id", $id)->first(self::DESTINATION);
            },
        );
        return ApiResponse::success($r, $output, 201);
    }

    public function approve(InboundRequest $r, int $organization, int $destination): JsonResponse
    {
        $output = $this->access->change(
            $r,
            $organization,
            "own",
            "inbound.destination_approved",
            function () use ($r, $organization, $destination): array {
                $row = DB::table("inbound_destinations")
                    ->where("organization_id", $organization)
                    ->where("id", $destination);
                $row->firstOrFail();
                $row->where("status", "draft")->update([
                    "status" => "approved",
                    "approved_by" => $r->user()->id,
                ]);
                // An approved number that routes to programmable voice is handed to the call server now.
                if (config('dialer.softphone.did_routes_file') !== '') {
                    DB::afterCommit(static fn () => app(\App\Modules\Agents\ExtensionRouting::class)->sync());
                }
                return (array) DB::table("inbound_destinations")
                    ->where("id", $destination)
                    ->first(self::DESTINATION);
            },
        );
        return ApiResponse::success($r, $output);
    }

    /** Takes an approved destination back to a draft: it stops being routed until it is approved again. */
    public function revoke(InboundRequest $r, int $organization, int $destination): JsonResponse
    {
        $output = $this->access->change(
            $r,
            $organization,
            "own",
            "inbound.destination_reverted",
            function () use ($organization, $destination): array {
                $row = DB::table("inbound_destinations")
                    ->where("organization_id", $organization)
                    ->where("id", $destination);
                $row->firstOrFail();
                $row->where("status", "approved")->update(["status" => "draft", "approved_by" => null]);
                if (config('dialer.softphone.did_routes_file') !== '') {
                    DB::afterCommit(static fn () => app(\App\Modules\Agents\ExtensionRouting::class)->sync());
                }
                return (array) DB::table("inbound_destinations")
                    ->where("id", $destination)
                    ->first(self::DESTINATION);
            },
        );
        return ApiResponse::success($r, $output);
    }

    /**
     * Takes a number out of the number inventory together with its settings. A number that is still in use (added to a
     * campaign, an extension's outbound caller ID, or part of a call flow) is refused until it is released there.
     */
    public function remove(InboundRequest $r, int $organization, int $destination): JsonResponse
    {
        $output = $this->access->change($r, $organization, 'manage', 'inbound.number_removed', function () use ($organization, $destination): array {
            $row = DB::table('inbound_destinations')->where('organization_id', $organization)->where('id', $destination)->where('kind', 'did')->lockForUpdate()->first();
            abort_if($row === null, 404);
            $national = \App\Modules\Agents\SoftphoneDids::national(substr((string) $row->code, 4));
            $uses = [];
            if ($national !== '') {
                foreach (DB::table('campaign_dids')->where('organization_id', $organization)->pluck('did') as $did) {
                    if (\App\Modules\Agents\SoftphoneDids::national((string) $did) === $national) {
                        $uses[] = 'it is added to a campaign (remove it on the Campaigns page)';
                        break;
                    }
                }
                foreach (ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')->get() as $line) {
                    if (\App\Modules\Agents\SoftphoneDids::national((string) ($line->fields['caller_id'] ?? '')) === $national) {
                        $uses[] = 'it is the outbound number of extension '.($line->fields['number'] ?? '');
                    }
                }
            }
            if (DB::table('inbound_flows')->where('organization_id', $organization)->where('did_id', $destination)->exists()) {
                $uses[] = 'a call flow uses it';
            }
            if ($uses !== []) {
                throw ValidationException::withMessages(['number' => ['This number cannot be removed yet: '.implode('; ', $uses).'.']]);
            }
            ConfigurationRecord::where('organization_id', $organization)->whereIn('kind', ['did-preferences', 'did-vicidial'])->where('name', (string) $destination)->get()
                ->each(fn (ConfigurationRecord $record) => $record->delete());
            DB::table('inbound_destinations')->where('id', $destination)->delete();
            if (config('dialer.softphone.did_routes_file') !== '') {
                DB::afterCommit(static fn () => app(\App\Modules\Agents\ExtensionRouting::class)->sync());
            }

            return ['id' => $destination];
        });

        return ApiResponse::success($r, $output);
    }

    public function flows(InboundRequest $r, int $organization): JsonResponse
    {
        DirectoryAccess::scope($r->user(), $organization);
        $rows = DB::table("inbound_flows")
            ->where("organization_id", $organization)
            ->orderBy("name")
            ->orderBy("id")
            ->paginate($r->integer("per_page", 25));
        return ApiResponse::page($r, $rows, $this->flowView(...));
    }

    public function storeFlow(InboundRequest $r, int $organization, ?int $flow = null): JsonResponse
    {
        $output = $this->access->change($r, $organization, "manage", "inbound.flow_saved", function () use (
            $r,
            $organization,
            $flow,
        ): array {
            $data = $r->validated();
            $existing = $flow
                ? DB::table("inbound_flows")
                    ->where(["id" => $flow, "organization_id" => $organization])
                    ->firstOrFail()
                : null;
            if ($existing) {
                abort_unless($existing->version === $r->integer("expected_version"), 409);
            }
            if (
                !DB::table("inbound_destinations")
                    ->where([
                        "id" => $data["did_id"],
                        "organization_id" => $organization,
                        "kind" => "did",
                        "status" => "approved",
                    ])
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    "did_id" => ["Select an approved DID in this organization."],
                ]);
            }
            $this->graph->validate($organization, $data["graph"]);
            $record = [
                "name" => $data["name"],
                "did_id" => $data["did_id"],
                "graph" => json_encode($data["graph"], JSON_THROW_ON_ERROR),
                "version" => ($existing->version ?? 0) + 1,
            ];
            if ($existing) {
                DB::table("inbound_flows")->where("id", $flow)->update($record);
            } else {
                $flow = DB::table("inbound_flows")->insertGetId([
                    "organization_id" => $organization,
                    ...$record,
                ]);
            }
            return $this->flowView(DB::table("inbound_flows")->where("id", $flow)->first());
        });
        return ApiResponse::success($r, $output, $flow ? 200 : 201);
    }

    public function history(InboundRequest $r, int $organization): JsonResponse
    {
        DirectoryAccess::scope($r->user(), $organization);
        $rows = CallRecord::where("organization_id", $organization)
            ->where("direction", "inbound")
            ->orderByDesc("last_event_at")
            ->orderByDesc("id")
            ->paginate($r->integer("per_page", 25));
        return ApiResponse::page(
            $r,
            $rows,
            fn(CallRecord $row) => [
                "call_id" => $row->id,
                "correlation_id" => $row->correlation_id,
                "state" => $row->state,
                "queue_code" => $row->queue_code,
                "source" => "synthetic",
                "observed_at" => $row->last_event_at->utc()->toISOString(),
                "stale" => $row->last_event_at->lt(now()->subMinutes(5)),
            ],
        );
    }

    private function flowView(object $row): array
    {
        return [
            "id" => $row->id,
            "organization_id" => $row->organization_id,
            "name" => $row->name,
            "did_id" => $row->did_id,
            "version" => $row->version,
            "graph" => json_decode($row->graph, true, flags: JSON_THROW_ON_ERROR),
        ];
    }
}
