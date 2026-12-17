<?php

declare(strict_types=1);

namespace App\Modules\Campaigns;

use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;

/**
 * Gives every number that was added before numbers had names a name: the description already kept for it in the DID
 * inventory (VICIdial's DID description), otherwise its campaign's name ("Inbound" for a number of every campaign),
 * numbered when a campaign has several. Numbers that already have a name are left alone.
 */
final class CampaignDidNames
{
    public function backfill(): int
    {
        $count = 0;
        foreach (DB::table('campaign_dids')->whereNull('name')->orWhere('name', '')->distinct()->pluck('organization_id') as $organization) {
            $organization = (int) $organization;
            $descriptions = $this->descriptions($organization);
            $taken = [];
            foreach (DB::table('campaign_dids')->where('organization_id', $organization)->whereNotNull('name')->where('name', '<>', '')->pluck('name') as $name) {
                $taken[mb_strtolower((string) $name)] = true;
            }
            $rows = DB::table('campaign_dids as d')->leftJoin('campaigns as c', 'c.id', '=', 'd.campaign_id')->where('d.organization_id', $organization)
                ->where(fn ($q) => $q->whereNull('d.name')->orWhere('d.name', ''))->orderBy('d.id')->get(['d.id', 'd.did', 'c.name as campaign_name']);
            foreach ($rows as $row) {
                $base = $descriptions[self::national((string) $row->did)] ?? ($row->campaign_name !== null ? (string) $row->campaign_name : 'Inbound');
                $name = mb_substr($base, 0, 80);
                for ($n = 2; isset($taken[mb_strtolower($name)]); $n++) {
                    $name = mb_substr($base, 0, 76).' '.$n;
                }
                $taken[mb_strtolower($name)] = true;
                $count += DB::table('campaign_dids')->where('id', $row->id)->update(['name' => $name]);
            }
        }

        return $count;
    }

    /** @return array<string, string> national number => description typed in the DID inventory */
    private function descriptions(int $organization): array
    {
        $records = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'did-vicidial')->get()->keyBy('name');
        $found = [];
        foreach (DB::table('inbound_destinations')->where('organization_id', $organization)->where('kind', 'did')->get(['id', 'code', 'name']) as $row) {
            $national = self::national(substr((string) $row->code, 4));
            $text = trim((string) ($records->get((string) $row->id)?->fields['did_description'] ?? ''));
            if ($text === '' && self::national((string) $row->name) !== $national) {
                $text = trim((string) $row->name);
            }
            if ($national !== '' && $text !== '') {
                $found[$national] = $text;
            }
        }

        return $found;
    }

    private static function national(string $number): string
    {
        $digits = preg_replace('/\D/', '', $number) ?? '';

        return strlen($digits) === 11 && $digits[0] === '1' ? substr($digits, 1) : $digits;
    }
}
