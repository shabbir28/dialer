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
        'shift' => ['Shift', '/^[A-Za-z0-9_-]{1,20}$/D', 'shift_name', ['shift_name', 'shift_start_time', 'shift_length', 'report_option']],
        'template' => ['Conf template', '/^[A-Za-z0-9_-]{1,15}$/D', 'template_name', ['template_name']],
        'conference' => ['Conference', '/^[0-9]{1,7}$/D', null, ['server_ip', 'extension']],
        'screen_label' => ['Screen label', '/^[A-Za-z0-9_-]{1,20}$/D', 'label_name', ['label_name']],
        'screen_color' => ['Screen colors', '/^[A-Za-z0-9_-]{1,20}$/D', 'colors_name', ['colors_name', 'active']],
        'system_status' => ['Status', '/^[A-Za-z0-9_-]{1,6}$/D', 'status_name', ['status_name', 'selectable', 'human_answered', 'category', 'sale', 'dnc', 'customer_contact', 'not_interested', 'unworkable', 'scheduled_callback', 'completed', 'answering_machine']],
        'status_group' => ['Status group', '/^[A-Za-z0-9_-]{1,20}$/D', 'status_group_notes', ['status_group_notes']],
        'cid_group' => ['CID group', '/^[A-Za-z0-9_-]{1,20}$/D', 'cid_group_notes', ['cid_group_notes', 'cid_group_type']],
        'voicemail' => ['Voicemail box', '/^[0-9]{1,10}$/D', 'fullname', ['fullname', 'active', 'email', 'delete_vm_after_email']],
        'moh' => ['Music on hold', '/^[A-Za-z0-9_-]{1,100}$/D', 'moh_name', ['moh_name', 'active', 'random']],
        'vm_group' => ['VM message group', '/^[A-Za-z0-9_-]{1,100}$/D', 'leave_vm_message_group_notes', ['leave_vm_message_group_notes', 'active']],
        'setting_container' => ['Settings container', '/^[A-Za-z0-9_-]{1,40}$/D', 'container_notes', ['container_notes', 'container_type']],
        'ip_list' => ['IP list', '/^[A-Za-z0-9_-]{1,30}$/D', 'ip_list_name', ['ip_list_name', 'active']],
        'queue_group' => ['Queue group', '/^[A-Za-z0-9_-]{1,20}$/D', 'queue_group_name', ['queue_group_name', 'active']],
        'campaign_group' => ['Campaign group', '/^[A-Za-z0-9_-]{1,20}$/D', 'campaign_group_name', ['campaign_group_name', 'active', 'campaigns', 'junior_groups', 'senior_groups', 'transfer_connect', 'campaign_modes']],
        'phone_alias' => ['Phone alias', '/^[A-Za-z0-9_-]{1,20}$/D', 'alias_name', ['alias_name', 'logins_list']],
        'group_alias' => ['Group alias', '/^[A-Za-z0-9_-]{1,30}$/D', 'group_alias_name', ['group_alias_name', 'caller_id_number', 'user_group']],
        'loader_template' => ['Loader template', '/^[A-Za-z0-9_-]{1,30}$/D', 'template_name', ['template_name', 'list_id', 'layout']],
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
