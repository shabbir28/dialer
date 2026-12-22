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
        $used = $this->used($organization);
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

    /** @return array<string, true> the numbers an extension uses as caller ID or a campaign has */
    public function used(int $organization): array
    {
        $used = [];
        foreach (ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')->get() as $row) {
            $used[SoftphoneDids::national((string) ($row->fields['caller_id'] ?? ''))] = true;
        }
        foreach (DB::table('campaign_dids')->where('organization_id', $organization)->pluck('did') as $did) {
            $used[SoftphoneDids::national((string) $did)] = true;
        }

        return $used;
    }

    /** Who holds the number now: an extension (caller ID or inbound route) or a campaign; empty when nobody does. */
    public function holder(int $organization, string $national): string
    {
        foreach (ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')->get() as $row) {
            if (SoftphoneDids::national((string) ($row->fields['caller_id'] ?? '')) === $national) {
                return 'extension '.($row->fields['number'] ?? $row->name).' ('.$row->name.')';
            }
        }
        foreach (DB::table('campaign_dids')->where('organization_id', $organization)->get(['did', 'campaign_id']) as $row) {
            if (SoftphoneDids::national((string) $row->did) === $national) {
                return 'a campaign';
            }
        }

        return 'an inbound route';
    }

    /** Whether the number is in the DID inventory already, in any state. */
    public function known(int $organization, string $national): bool
    {
        foreach (DB::table('inbound_destinations')->where('organization_id', $organization)->where('kind', 'did')->pluck('code') as $code) {
            if (SoftphoneDids::national(substr((string) $code, 4)) === $national) {
                return true;
            }
        }

        return false;
    }

    /** Adds a number typed on the Add Agent form to the inventory, approved, so it can be given to that agent. @return array{number: string, display: string, label: string, destination_id: int} */
    public function register(int $organization, string $national, int $approver): array
    {
        $display = SoftphoneDids::display($national);
        $id = (int) DB::table('inbound_destinations')->insertGetId([
            'organization_id' => $organization, 'code' => 'did_'.$national, 'name' => $display, 'kind' => 'did', 'status' => 'approved', 'approved_by' => $approver,
        ]);

        return ['number' => $national, 'display' => $display, 'label' => '', 'destination_id' => $id];
    }
}
