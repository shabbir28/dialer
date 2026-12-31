<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use App\Modules\Workspace\ConfigurationRecord;
use Carbon\CarbonImmutable;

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

        return ['version' => $record?->version ?? 0, 'settings' => $values, 'reset_at' => self::resetCutoff($stored)?->toIso8601String(),
            'changed_at' => $record?->updated_at?->toIso8601String()];
    }

    /**
     * When the list's called statuses were last reset: the manual reset, or the latest of today's scheduled Reset Times that has
     * already passed (HHMM values separated by dashes). Daily Reset Limit caps how many of today's times count (-1 or empty: all).
     * Calls before this moment do not count.
     */
    public static function resetCutoff(array $fields, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        $now ??= CarbonImmutable::now();
        $manual = isset($fields['reset_at']) ? CarbonImmutable::parse($fields['reset_at']) : null;
        $times = array_values(array_filter(array_map('trim', explode('-', (string) ($fields['reset_time'] ?? ''))), fn (string $t): bool => preg_match('/^([01][0-9]|2[0-3])[0-5][0-9]$/D', $t) === 1));
        sort($times);
        $limit = (int) ($fields['daily_reset_limit'] ?? -1);
        if ($limit > 0) {
            $times = array_slice($times, 0, $limit);
        }
        $scheduled = null;
        foreach ($times as $time) {
            $moment = $now->setTime((int) substr($time, 0, 2), (int) substr($time, 2, 2));
            if ($moment <= $now && ($scheduled === null || $moment > $scheduled)) {
                $scheduled = $moment;
            }
        }

        return $manual === null ? $scheduled : ($scheduled === null || $manual > $scheduled ? $manual : $scheduled);
    }
}
