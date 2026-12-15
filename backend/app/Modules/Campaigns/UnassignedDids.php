<?php

declare(strict_types=1);

namespace App\Modules\Campaigns;

use App\Modules\Agents\SoftphoneDids;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;

/**
 * The numbers of the DID inventory that nobody uses yet: not the caller ID of an extension (outbound), not routed to
 * anything (inbound) and not added to a campaign. Only these can be given to a new user.
 */
final class UnassignedDids
{
    /** @return list<array{number: string, display: string, label: string, destination_id: int}> */
    public function list(int $organization): array
    {
        $used = [];
        foreach (ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')->get() as $row) {
            $used[SoftphoneDids::national((string) ($row->fields['caller_id'] ?? ''))] = true;
        }
        foreach (DB::table('campaign_dids')->where('organization_id', $organization)->pluck('did') as $did) {
            $used[SoftphoneDids::national((string) $did)] = true;
        }
        $routed = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'did-preferences')->get()
            ->filter(fn (ConfigurationRecord $row): bool => ($row->fields['route_type'] ?? null) !== null && ($row->fields['active'] ?? true) !== false)
            ->pluck('name')->flip();
        $found = [];
        foreach (DB::table('inbound_destinations')->where('organization_id', $organization)->where('kind', 'did')->where('status', 'approved')->orderBy('name')->orderBy('id')->get(['id', 'code', 'name']) as $row) {
            $national = SoftphoneDids::national(substr((string) $row->code, 4));
            if ($national === '' || isset($used[$national]) || isset($routed[(string) $row->id]) || isset($found[$national])) {
                continue;
            }
            $label = (string) $row->name;
            $found[$national] = ['number' => $national, 'display' => SoftphoneDids::display($national),
                'label' => SoftphoneDids::national($label) === $national ? '' : $label, 'destination_id' => (int) $row->id];
        }

        return array_values($found);
    }
}
