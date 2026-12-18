<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

use App\Modules\Agents\SoftphoneDids;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;

/** Where a number of the inventory is still in use, so it is not removed or renumbered underneath that. */
final class NumberUsage
{
    /** @return list<string> reasons, empty when the number is free */
    public function reasons(int $organization, object $destination): array
    {
        $national = SoftphoneDids::national(substr((string) $destination->code, 4));
        $uses = [];
        if ($national !== '') {
            foreach (DB::table('campaign_dids')->where('organization_id', $organization)->pluck('did') as $did) {
                if (SoftphoneDids::national((string) $did) === $national) {
                    $uses[] = 'it is added to a campaign (remove it on the Campaigns page)';
                    break;
                }
            }
            foreach (ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')->get() as $line) {
                if (SoftphoneDids::national((string) ($line->fields['caller_id'] ?? '')) === $national) {
                    $uses[] = 'it is the outbound number of extension '.($line->fields['number'] ?? '');
                }
            }
        }
        if (DB::table('inbound_flows')->where('organization_id', $organization)->where('did_id', $destination->id)->exists()) {
            $uses[] = 'a call flow uses it';
        }

        return $uses;
    }
}
