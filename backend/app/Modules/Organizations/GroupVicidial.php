<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;

/**
 * The VICIdial Modify User Group settings of a team: the fields of resources/user-group-vicidial.json and five lists
 * (allowed campaigns, allowed reports, agent status viewable groups, admin viewable groups, shifts). An empty list means "all".
 */
final class GroupVicidial
{
    public const LISTS = ['campaigns', 'allowed_reports', 'agent_status_viewable_groups', 'admin_viewable_groups', 'shifts'];

    /** @return array<string, array<string, mixed>> */
    public static function catalog(): array
    {
        $fields = [];
        foreach (self::sections() as $section) {
            foreach ($section['fields'] as $field) {
                $fields[$field['key']] = $field;
            }
        }

        return $fields;
    }

    public static function sections(): array
    {
        return json_decode((string) file_get_contents(resource_path('user-group-vicidial.json')), true)['sections'];
    }

    public static function record(int $organization, int $team): ?ConfigurationRecord
    {
        return ConfigurationRecord::where('organization_id', $organization)->where('kind', 'user-group-vicidial')->where('name', (string) $team)->first();
    }

    /** @return array{version:int, settings:array<string,string>, lists:array<string,list<string>>} */
    public static function view(int $organization, int $team): array
    {
        $record = self::record($organization, $team);
        $stored = $record?->fields ?? [];
        $settings = [];
        foreach (self::catalog() as $key => $field) {
            $settings[$key] = (string) ($stored[$key] ?? $field['default']);
        }
        $lists = [];
        foreach (self::LISTS as $key) {
            $lists[$key] = array_values(array_map('strval', $stored[$key] ?? []));
        }

        return ['version' => $record?->version ?? 0, 'settings' => $settings, 'lists' => $lists];
    }

    /**
     * What the group of a member decides for them, or null when the member has no group or the group was never saved on this screen
     * (then nothing changes for them).
     *
     * @return array{settings:array<string,string>, lists:array<string,list<string>>}|null
     */
    public static function forMember(int $organization, int $user): ?array
    {
        $team = DB::table('organization_memberships')->where('organization_id', $organization)->where('user_id', $user)->value('team_id');
        if ($team === null || self::record($organization, (int) $team) === null) {
            return null;
        }
        $view = self::view($organization, (int) $team);

        return ['settings' => $view['settings'], 'lists' => $view['lists']];
    }
}
