<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

use Illuminate\Support\Facades\DB;

/**
 * The user group's Admin, Agent and API IP Whitelists. Each names an IP List of the Admin screens (an active list of addresses, CIDR
 * ranges or wildcards such as 10.0.*). A group that never set the screen, or left the whitelist off, is not restricted; a whitelist that
 * names a list that does not exist, or one with no addresses, refuses everyone so a typo cannot open access. An inactive list is off.
 */
final class IpAccess
{
    public const KINDS = ['admin', 'agent', 'api'];

    public static function allowed(int $organization, int $user, string $kind, string $ip): bool
    {
        $group = GroupVicidial::forMember($organization, $user);
        $name = trim((string) ($group['settings'][$kind.'_ip_list'] ?? ''));
        if ($name === '' || str_contains($name, 'DISABLED')) {
            return true;
        }
        $row = DB::table('admin_records')->where('organization_id', $organization)->where('kind', 'ip_list')->where('code', $name)->first(['settings']);
        if ($row === null) {
            return false;
        }
        $settings = json_decode((string) $row->settings, true) ?: [];
        if (($settings['active'] ?? 'N') !== 'Y') {
            return true;
        }
        $entries = array_filter(array_map(fn (string $line): string => trim(preg_replace('/\s*#.*$/', '', $line) ?? ''), preg_split('/\R/', (string) ($settings['ip_address'] ?? '')) ?: []));
        foreach ($entries as $entry) {
            if (self::matches($entry, $ip)) {
                return true;
            }
        }

        return false;
    }

    private static function matches(string $entry, string $ip): bool
    {
        if ($entry === $ip) {
            return true;
        }
        if (str_contains($entry, '/')) {
            [$base, $bits] = explode('/', $entry, 2);
            $a = @inet_pton($base);
            $b = @inet_pton($ip);
            if ($a === false || $b === false || strlen($a) !== strlen($b) || ! ctype_digit($bits) || (int) $bits > strlen($a) * 8) {
                return false;
            }
            $bits = (int) $bits;
            $bytes = intdiv($bits, 8);
            if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
                return false;
            }
            if ($bits % 8 === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $bits % 8)) & 0xFF;

            return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
        }

        return str_contains($entry, '*') && fnmatch($entry, $ip);
    }
}
