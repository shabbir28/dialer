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

    /** Clears the number from the extensions that use it as their outbound number; the extensions themselves stay. */
    public function releaseFromExtensions(int $organization, object $destination): void
    {
        $national = SoftphoneDids::national(substr((string) $destination->code, 4));
        if ($national === '') {
            return;
        }
        foreach (ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')->get() as $line) {
            if (SoftphoneDids::national((string) ($line->fields['caller_id'] ?? '')) === $national) {
                $fields = $line->fields;
                unset($fields['caller_id']);
                $line->fields = $fields;
                $line->version = $line->version + 1;
                $line->save();
            }
        }
    }

    /** Renumbers every place that uses the number (campaign numbers, extension outbound numbers); call flows follow by id. */
    public function moveTo(int $organization, object $destination, string $newCode): void
    {
        $old = SoftphoneDids::national(substr((string) $destination->code, 4));
        $digits = substr($newCode, 4);
        $new = SoftphoneDids::national($digits);
        if ($old === '') {
            return;
        }
        foreach (DB::table('campaign_dids')->where('organization_id', $organization)->get(['id', 'did']) as $row) {
            if (SoftphoneDids::national((string) $row->did) === $old) {
                DB::table('campaign_dids')->where('id', $row->id)->update(['did' => $digits]);
            }
        }
        foreach (ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')->get() as $line) {
            if (SoftphoneDids::national((string) ($line->fields['caller_id'] ?? '')) === $old) {
                $line->fields = [...$line->fields, 'caller_id' => $new];
                $line->version = $line->version + 1;
                $line->save();
            }
        }
    }
}
