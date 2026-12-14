<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use Illuminate\Support\Facades\DB;

/**
 * The CID Groups of the Admin screens: the outbound caller ids a campaign picks from. Each line of the group is
 * "AREACODE,CallerID,Description,Active Y/N"; an AREACODE group matches the dialed number's area code, a STATE group the
 * lead's state and a NONE group takes any active line at random. Null when nothing matches, so the usual caller id stays.
 */
final class CidGroup
{
    public static function pick(int $organization, string $group, string $destination): ?string
    {
        $group = trim($group);
        if ($group === '' || str_contains($group, 'DISABLED') || str_contains($group, 'NONE')) {
            return null;
        }
        $row = DB::table('admin_records')->where('organization_id', $organization)->where('kind', 'cid_group')->where('code', $group)->value('settings');
        if (! is_string($row)) {
            return null;
        }
        $settings = json_decode($row, true) ?: [];
        $digits = preg_replace('/\D/', '', $destination) ?? '';
        $national = strlen($digits) === 11 && $digits[0] === '1' ? substr($digits, 1) : $digits;
        $key = match ($settings['cid_group_type'] ?? 'AREACODE') {
            'AREACODE' => substr($national, 0, 3),
            'STATE' => strtoupper((string) DB::table('lead_records')->where('organization_id', $organization)->whereNull('deleted_at')
                ->whereIn(DB::raw("attributes->>'phone_number'"), array_values(array_unique([$destination, $digits, '+'.$digits, $national, '1'.$national])))->value(DB::raw("attributes->>'state'"))),
            default => '',
        };
        $matches = [];
        foreach (preg_split('/\R/', (string) ($settings['cids'] ?? '')) ?: [] as $line) {
            $cells = array_map('trim', explode(',', $line));
            $cid = preg_replace('/\D/', '', $cells[1] ?? '') ?? '';
            if (strlen($cid) < 7 || strlen($cid) > 15 || strtoupper($cells[3] ?? 'Y') === 'N') {
                continue;
            }
            if (($settings['cid_group_type'] ?? 'AREACODE') === 'NONE' || ($key !== '' && strtoupper($cells[0] ?? '') === $key)) {
                $matches[] = strlen($cid) === 11 && $cid[0] === '1' ? substr($cid, 1) : $cid;
            }
        }

        return $matches === [] ? null : $matches[array_rand($matches)];
    }
}
