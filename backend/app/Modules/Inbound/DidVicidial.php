<?php

declare(strict_types=1);

namespace App\Modules\Inbound;

use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The VICIdial Modify DID settings of an inbound number: the fields of resources/did-vicidial.json plus its Admin User Group. */
final class DidVicidial
{
    public const KIND = 'did-vicidial';
    /** In-group values that are not a record of ours. */
    private const FIXED_GROUPS = ['', '---NONE---', 'AGENTDIRECT'];
    /** The data a route needs, by DID Route. */
    private const NEEDS = ['AGENT' => 'user', 'EXTEN' => 'extension', 'VOICEMAIL' => 'voicemail_ext', 'VMAIL_NO_INST' => 'voicemail_ext', 'PHONE' => 'phone', 'IN_GROUP' => 'group_id', 'CALLMENU' => 'menu_id'];

    /** @return list<array{name: string, fields: list<array<string, mixed>>}> */
    public static function sections(): array
    {
        return json_decode((string) file_get_contents(resource_path('did-vicidial.json')), true)['sections'];
    }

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

    public static function record(int $organization, int $destination): ?ConfigurationRecord
    {
        return ConfigurationRecord::where('organization_id', $organization)->where('kind', self::KIND)->where('name', (string) $destination)->first();
    }

    /** @return array{version: int, user_group_id: int|null, settings: array<string, string>} */
    public static function view(int $organization, int $destination): array
    {
        $record = self::record($organization, $destination);
        $stored = $record?->fields ?? [];
        $settings = [];
        foreach (self::catalog() as $key => $field) {
            $settings[$key] = (string) ($stored[$key] ?? $field['default']);
        }

        return ['version' => $record?->version ?? 0, 'user_group_id' => isset($stored['user_group_id']) ? (int) $stored['user_group_id'] : null, 'settings' => $settings];
    }

    /**
     * VICIdial refuses a route whose target is empty or unknown: the settings (with the defaults of what was not sent) must
     * name what the route and the filter action need, and an in-group must be one that exists.
     *
     * @param array<string, string> $settings
     */
    public static function check(int $organization, array $settings): void
    {
        $errors = [];
        $need = function (string $route, string $prefix) use ($settings, &$errors): void {
            $key = self::NEEDS[$route] ?? null;
            if ($key !== null && trim($settings[$prefix.$key] ?? '') === '') {
                $errors['settings.'.$prefix.$key] = ['This route needs a value here.'];
            }
        };
        $need($settings['did_route'], '');
        $filter = $settings['filter_inbound_number'];
        if ($filter !== 'DISABLED') {
            $need($settings['filter_action'], 'filter_');
            if (in_array($filter, ['GROUP', 'GROUP_AREACODE'], true) && trim($settings['filter_phone_group_id']) === '') {
                $errors['settings.filter_phone_group_id'] = ['Name the phone group to filter on.'];
            }
            if ($filter === 'URL' && ! preg_match('#^https?://[^\s]+$#D', $settings['filter_url'])) {
                $errors['settings.filter_url'] = ['Enter an http or https address.'];
            }
        }
        $menus = DB::table('call_menus')->where('organization_id', $organization)->pluck('code')->all();
        foreach (['menu_id' => $settings['did_route'], 'filter_menu_id' => $filter !== 'DISABLED' ? $settings['filter_action'] : ''] as $key => $route) {
            if ($route === 'CALLMENU' && trim($settings[$key]) !== '' && ! in_array($settings[$key], $menus, true)) {
                $errors['settings.'.$key] = ['Choose a call menu that exists.'];
            }
        }
        $phoneGroups = DB::table('filter_phone_groups')->where('organization_id', $organization)->pluck('code')->all();
        foreach (['pre_filter_phone_group_id', 'filter_phone_group_id'] as $key) {
            if (trim($settings[$key]) !== '' && $settings[$key] !== '---NONE---' && ! in_array($settings[$key], $phoneGroups, true)) {
                $errors['settings.'.$key] = ['Choose a filter phone group that exists.'];
            }
        }
        $groups = null;
        foreach (self::catalog() as $key => $field) {
            if (($field['ref'] ?? '') === 'ingroup' && ! in_array($settings[$key], self::FIXED_GROUPS, true)) {
                $groups ??= DB::table('inbound_groups')->where('organization_id', $organization)->pluck('code')->all();
                if (! in_array($settings[$key], $groups, true)) {
                    $errors['settings.'.$key] = ['Choose an in-group that exists.'];
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
