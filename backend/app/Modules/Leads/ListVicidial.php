<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Workspace\ConfigurationRecord;

/** The VICIdial Modify List settings of a lead list, kept beside its own list settings (kind list-vicidial). */
final class ListVicidial
{
    /** @return array<string, array<string, mixed>> */
    public static function catalog(): array
    {
        static $fields = null;
        if ($fields === null) {
            $fields = [];
            foreach (json_decode((string) file_get_contents(resource_path('list-vicidial.json')), true)['sections'] as $section) {
                foreach ($section['fields'] as $field) {
                    $fields[$field['key']] = $field;
                }
            }
        }

        return $fields;
    }

    public static function sections(): array
    {
        return json_decode((string) file_get_contents(resource_path('list-vicidial.json')), true)['sections'];
    }

    public static function record(int $organization, int $list): ?ConfigurationRecord
    {
        return ConfigurationRecord::where('organization_id', $organization)->where('kind', 'list-vicidial')->where('name', (string) $list)->first();
    }

    /** @return array{version:int, settings:array<string,string>, reset_at:?string} */
    public static function view(int $organization, int $list): array
    {
        $record = self::record($organization, $list);
        $stored = $record?->fields ?? [];
        $values = [];
        foreach (self::catalog() as $key => $field) {
            $values[$key] = (string) ($stored[$key] ?? $field['default']);
        }

        return ['version' => $record?->version ?? 0, 'settings' => $values, 'reset_at' => $stored['reset_at'] ?? null];
    }
}
