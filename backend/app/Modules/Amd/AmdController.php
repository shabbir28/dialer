<?php

declare(strict_types=1);

namespace App\Modules\Amd;

use App\Modules\Campaigns\CampaignAccess;
use App\Modules\Dialing\CampaignDialerSettings;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The AMD module: the setup checklist, the two checks that call AMDY.IO, and the Active / Inactive switch of each whole campaign. */
final class AmdController
{
    public function __construct(private readonly AmdSetup $setup, private readonly DirectoryAccess $access, private readonly CampaignAccess $campaigns) {}

    public function index(Request $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->setup->status($organization));
    }

    public function run(Request $request, int $organization, string $step): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        abort_unless($request->user()->hasPermission('monitoring.manage', $organization) && in_array($step, ['register', 'connect'], true), 403);
        $this->setup->run($organization, (int) $request->user()->getKey(), $step);

        return ApiResponse::success($request, $this->setup->status($organization));
    }

    /** The whole campaigns the member may see, each with its AMD switch and how many machines it met today. */
    public function campaigns(Request $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->rows($request, $organization));
    }

    public function update(Request $request, int $organization, int $campaign): JsonResponse
    {
        $input = $this->validated($request);
        abort_unless($request->user()->hasPermission('monitoring.manage', $organization), 403);
        $this->access->change($request, $organization, 'manage', 'amd.campaign_changed', function () use ($request, $organization, $campaign, $input): array {
            $row = $this->visible($request, $organization)->where('id', $campaign)->first() ?? throw new NotFoundHttpException();
            $this->set($organization, (int) $row->id, $input);

            return ['id' => (int) $row->id];
        });

        return ApiResponse::success($request, $this->rows($request, $organization));
    }

    /** Switch AMD on or off for every campaign the member can see. */
    public function updateAll(Request $request, int $organization): JsonResponse
    {
        $input = $this->validated($request);
        abort_unless($request->user()->hasPermission('monitoring.manage', $organization), 403);
        $this->access->change($request, $organization, 'manage', 'amd.campaigns_changed', function () use ($request, $organization, $input): array {
            foreach ($this->visible($request, $organization)->pluck('id') as $id) {
                $this->set($organization, (int) $id, $input);
            }

            return ['id' => $organization];
        });

        return ApiResponse::success($request, $this->rows($request, $organization));
    }

    private function visible(Request $request, int $organization): \Illuminate\Database\Query\Builder
    {
        return $this->campaigns->scope(DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')->whereNull('parent_id'), $request->user(), $organization);
    }

    /** @return array{enabled?: bool, calls?: string} */
    private function validated(Request $request): array
    {
        $input = $request->validate(['enabled' => ['sometimes', 'boolean:strict'], 'calls' => ['sometimes', 'string', 'in:auto,manual,both']]);
        abort_if($input === [], 422, 'Send enabled or calls.');

        return $input;
    }

    /** @param array{enabled?: bool, calls?: string} $change */
    private function set(int $organization, int $campaign, array $change): void
    {
        $values = (isset($change['enabled']) ? ['amd_enabled' => $change['enabled']] : []) + (isset($change['calls']) ? ['amd_calls' => $change['calls']] : []);
        $exists = DB::table('campaign_dialer_settings')->where('organization_id', $organization)->where('campaign_id', $campaign)->exists();
        if ($exists) {
            DB::table('campaign_dialer_settings')->where('organization_id', $organization)->where('campaign_id', $campaign)->update($values + ['updated_at' => now()]);

            return;
        }
        // A campaign nobody configured gets the usual dialer defaults along with its AMD switch.
        DB::table('campaign_dialer_settings')->insert(['organization_id' => $organization, 'campaign_id' => $campaign, 'dial_level' => 1, 'dial_timeout' => CampaignDialerSettings::DEFAULT_TIMEOUT,
            'time_zones' => '[]', 'states' => '[]', 'created_at' => now(), 'updated_at' => now()] + $values);
    }

    /** The last AMD decisions (testing view): when, campaign, auto or manual, last four digits and what AMD said. */
    public function results(Request $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $visible = $this->campaigns->ids($request->user(), $organization);
        $rows = DB::table('amd_results as r')->leftJoin('campaigns as c', 'c.id', '=', 'r.campaign_id')->where('r.organization_id', $organization)
            ->when($visible !== null, fn ($q) => $q->whereIn('r.campaign_id', $visible === [] ? [0] : $visible))
            ->orderByDesc('r.id')->limit(25)->get(['r.id', 'r.kind', 'r.status', 'r.cause', 'r.number_tail', 'r.created_at', 'c.name as campaign']);

        return ApiResponse::success($request, $rows->map(fn (object $row): array => ['id' => (int) $row->id, 'kind' => $row->kind, 'status' => $row->status, 'cause' => $row->cause,
            'number' => $row->number_tail === null ? '' : '••••'.$row->number_tail, 'campaign' => $row->campaign,
            'at' => CarbonImmutable::parse($row->created_at)->utc()->toISOString()])->values()->all());
    }

    /** @return list<array{id: int, name: string, amd_enabled: bool, amd_calls: string, machines_today: int}> */
    private function rows(Request $request, int $organization): array
    {
        $campaigns = $this->visible($request, $organization)->orderBy('name')->get(['id', 'name']);
        $saved = DB::table('campaign_dialer_settings')->where('organization_id', $organization)->get(['campaign_id', 'amd_enabled', 'amd_calls'])->keyBy('campaign_id');
        $machines = DB::table('auto_dial_attempts')->where('organization_id', $organization)->where('outcome', 'machine')->where('created_at', '>=', CarbonImmutable::now()->startOfDay())
            ->selectRaw('campaign_id, count(*) as total')->groupBy('campaign_id')->pluck('total', 'campaign_id');

        return $campaigns->map(function (object $campaign) use ($saved, $machines, $organization): array {
            $group = CampaignDialerSettings::group($organization, (int) $campaign->id);

            return ['id' => (int) $campaign->id, 'name' => $campaign->name, 'amd_enabled' => (bool) ($saved[$campaign->id]->amd_enabled ?? true), 'amd_calls' => (string) ($saved[$campaign->id]->amd_calls ?? 'auto'),
                'machines_today' => (int) array_sum(array_map(fn (int $id): int => (int) ($machines[$id] ?? 0), $group))];
        })->values()->all();
    }
}
