<?php

declare(strict_types=1);

namespace App\Modules\AdminRecords;

/** The VICIdial Admin screens kept here, each with the settings of its modify screen (resources/admin-<kind>.json). */
final class AdminCatalog
{
    /** kind => [label, code pattern, name setting, summary settings] */
    public const KINDS = [
        'phone' => ['Phone', '/^[A-Za-z0-9_.@-]{1,100}$/D', 'fullname', ['dialplan_number', 'protocol', 'server_ip', 'status', 'fullname', 'voicemail_id']],
        'carrier' => ['Carrier', '/^[A-Za-z0-9_-]{1,15}$/D', 'carrier_name', ['carrier_name', 'server_ip', 'protocol', 'active']],
        'server' => ['Server', '/^[A-Za-z0-9_-]{1,10}$/D', 'server_description', ['server_description', 'server_ip', 'active', 'asterisk_version', 'max_vicidial_trunks', 'local_gmt']],
        'system' => ['System Settings', '/^SYSTEM$/D', null, []],
    ];
    public const SINGLETON = 'SYSTEM';

    /** @return array{title:string, sections:list<array{title:string, fields:list<array<string,mixed>>}>} */
    public static function catalog(string $kind): array
    {
        static $cache = [];

        return $cache[$kind] ??= json_decode((string) file_get_contents(resource_path('admin-'.$kind.'.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array<string,mixed>> key => field */
    public static function fields(string $kind): array
    {
        $out = [];
        foreach (self::catalog($kind)['sections'] as $section) {
            foreach ($section['fields'] as $field) {
                $out[$field['key']] = $field;
            }
        }

        return $out;
    }

    /** @return list<string> */
    public static function secretKeys(string $kind): array
    {
        return array_keys(array_filter(self::fields($kind), fn (array $f): bool => ($f['secret'] ?? false) === true));
    }

    /** @return array<string,string> the screen's defaults */
    public static function defaults(string $kind): array
    {
        return array_map(fn (array $f): string => (string) ($f['default'] ?? ''), self::fields($kind));
    }
}
