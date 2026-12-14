<?php

declare(strict_types=1);

namespace App\Modules\DialPolicy;

use App\Modules\Agents\SoftphoneAutoLead;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class HopperController
{
    public function __construct(private readonly DirectoryAccess $access, private readonly Hopper $hopper) {}

    public function show(DialPolicyRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->view($organization));
    }

    public function settings(DialPolicyRequest $request, int $organization): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'hopper.settings.updated', function () use ($request, $organization): array {
            $input = $request->validated();
            $values = array_intersect_key($input, ['enabled' => 1, 'size' => 1]) + ['updated_at' => now()];
            DB::table('hopper_settings')->updateOrInsert(['organization_id' => $organization], $values + ['created_at' => now()]);

            return $this->view($organization);
        });

        return ApiResponse::success($request, $data);
    }

    public function refill(DialPolicyRequest $request, int $organization, SoftphoneAutoLead $leads): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'hopper.refilled', function () use ($organization, $leads): array {
            $this->hopper->fill($organization, $leads);

            return $this->view($organization);
        });

        return ApiResponse::success($request, $data);
    }

    public function mix(DialPolicyRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);

        return ApiResponse::success($request, $this->mixRows($organization));
    }

    public function replaceMix(DialPolicyRequest $request, int $organization): JsonResponse
    {
        $data = $this->access->change($request, $organization, 'manage', 'list-mix.replaced', function () use ($request, $organization): array {
            $items = $request->validated('items');
            $ids = array_column($items, 'list_id');
            $owned = DB::table('lead_lists')->where('organization_id', $organization)->whereNull('deleted_at')->whereIn('id', $ids)->count();
            if ($owned !== count($ids)) {
                throw ValidationException::withMessages(['items' => ['Choose lead lists of this workspace.']]);
            }
            DB::table('list_mix_entries')->where('organization_id', $organization)->delete();
            foreach ($items as $item) {
                DB::table('list_mix_entries')->insert(['organization_id' => $organization, 'list_id' => $item['list_id'], 'weight' => $item['weight'], 'created_at' => now(), 'updated_at' => now()]);
            }

            return $this->mixRows($organization);
        });

        return ApiResponse::success($request, $data);
    }

    private function mixRows(int $organization): array
    {
        return DB::table('list_mix_entries as m')->join('lead_lists as l', 'l.id', '=', 'm.list_id')->where('m.organization_id', $organization)
            ->orderBy('m.list_id')->get(['m.list_id', 'l.name as list_name', 'm.weight'])
            ->map(fn ($row): array => ['list_id' => (int) $row->list_id, 'list_name' => $row->list_name, 'weight' => (int) $row->weight])->all();
    }

    private function view(int $organization): array
    {
        $settings = $this->hopper->settings($organization);
        $perList = DB::table('lead_hopper_entries as e')->join('lead_lists as l', 'l.id', '=', 'e.list_id')->where('e.organization_id', $organization)
            ->groupBy('e.list_id', 'l.name')->orderBy('e.list_id')->get(['e.list_id', 'l.name as list_name', DB::raw('count(*) as leads')])
            ->map(fn ($row): array => ['list_id' => (int) $row->list_id, 'list_name' => $row->list_name, 'leads' => (int) $row->leads])->all();

        return ['enabled' => $settings['enabled'], 'size' => $settings['size'],
            'filled_at' => $settings['filled_at'] === null ? null : \Illuminate\Support\Carbon::parse($settings['filled_at'])->toISOString(),
            'queued' => (int) array_sum(array_column($perList, 'leads')), 'per_list' => $perList];
    }
}
