<?php

declare(strict_types=1);

namespace App\Modules\Campaigns;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;

/** Reads the published settings of the campaigns a member works on (VICIdial screen settings and sub-screen tables). */
final class CampaignSettings
{
    /** The VICIdial settings the softphone follows for the agent's campaign. */
    public const AGENT_KEYS = ['per_call_notes', 'wrapup_seconds', 'wrapup_message', 'wrapup_bypass', 'disable_dispo_screen', 'disable_dispo_status',
        'dispo_max', 'dispo_max_dispo', 'pause_after_each_call', 'scheduled_callbacks', 'agent_pause_codes_active',
        'pause_max', 'ready_max_logout', 'manual_dial_filter', 'agent_screen_time_display', 'display_queue_count',
        'agent_display_dialable_leads', 'hide_call_log_info', 'scheduled_callbacks_alert', 'scheduled_callbacks_count', 'callback_days_limit',
        'callback_active_limit', 'callback_display_days', 'my_callback_option', 'show_previous_callback', 'callback_dnc', 'callback_useronly_move_minutes',
        'next_dial_my_callbacks', 'scheduled_callbacks_force_dial', 'scheduled_callbacks_auto_reschedule', 'callback_hours_block', 'callback_list_calltime',
        'callback_active_limit_override', 'scheduled_callbacks_timezones_container', 'local_call_time',
        'manual_dial_call_time_check', 'daily_limit_manual', 'daily_call_count_limit', 'campaign_recording', 'enable_xfer_presets', 'hide_xfer_number_to_dial',
        'xferconf_a_number', 'xferconf_b_number', 'xferconf_c_number', 'xferconf_d_number', 'xferconf_e_number', 'quick_transfer_button', 'campaign_description', 'use_campaign_dnc', 'use_other_campaign_dnc', 'cid_group_id', 'screen_labels', 'disable_alter_custphone', 'timer_action', 'timer_action_seconds', 'timer_action_message', 'agent_clipboard_copy', 'script_top_dispo', 'crm_popup_login', 'crm_login_address', 'pause_max_exceptions', 'pause_after_next_call', 'comments_dispo_screen', 'manual_dial_override', 'status_display_fields', 'comments_callback_screen', 'comments_all_tabs', 'dial_prefix', 'manual_dial_prefix',
        'dead_max', 'dead_max_dispo', 'dead_to_dispo', 'customer_gone_seconds', 'dead_trigger_action', 'dead_trigger_seconds', 'dead_trigger_repeat', 'dead_trigger_filename', 'xfer_groups', 'default_xfer_group'];

    /** What the softphone does when no campaign is set up on the VICIdial screens (today's behaviour). */
    private const NEUTRAL = ['per_call_notes' => 'ENABLED', 'wrapup_seconds' => '0', 'wrapup_message' => '', 'wrapup_bypass' => 'ENABLED',
        'disable_dispo_screen' => 'DISPO_ENABLED', 'disable_dispo_status' => '', 'dispo_max' => '0', 'dispo_max_dispo' => '', 'pause_after_each_call' => 'N',
        'scheduled_callbacks' => 'Y', 'agent_pause_codes_active' => 'N', 'pause_max' => '0', 'ready_max_logout' => '0', 'manual_dial_filter' => 'NONE',
        'agent_screen_time_display' => 'DISABLED', 'display_queue_count' => 'N', 'agent_display_dialable_leads' => 'N', 'hide_call_log_info' => 'N',
        'hotkeys_active' => 'Y', 'manual_dial_allowed' => 'Y', 'transfers_allowed' => 'Y', 'recording_allowed' => 'Y',
        'scheduled_callbacks_alert' => 'NONE', 'scheduled_callbacks_count' => 'ALL_ACTIVE', 'callback_days_limit' => '0', 'callback_active_limit' => '0',
        'callback_display_days' => '0', 'my_callback_option' => 'UNCHECKED', 'show_previous_callback' => 'ENABLED', 'callback_dnc' => 'DISABLED',
        'callback_useronly_move_minutes' => '0', 'next_dial_my_callbacks' => 'DISABLED', 'agent_only_callbacks_allowed' => 'N',
        'scheduled_callbacks_force_dial' => 'N', 'scheduled_callbacks_auto_reschedule' => 'DISABLED', 'callback_hours_block' => '0', 'callback_list_calltime' => 'DISABLED',
        'callback_active_limit_override' => 'N', 'scheduled_callbacks_timezones_container' => '', 'local_call_time' => '24hours',
        'manual_dial_call_time_check' => 'DISABLED', 'daily_limit_manual' => 'DISABLED', 'daily_call_count_limit' => '0', 'campaign_recording' => 'ONDEMAND',
        'enable_xfer_presets' => 'DISABLED', 'hide_xfer_number_to_dial' => 'DISABLED', 'xferconf_a_number' => '', 'xferconf_b_number' => '', 'xferconf_c_number' => '', 'xferconf_d_number' => '',
        'xferconf_e_number' => '', 'quick_transfer_button' => 'N', 'campaign_description' => '', 'use_campaign_dnc' => 'N', 'use_other_campaign_dnc' => '', 'cid_group_id' => '', 'screen_labels' => '', 'disable_alter_custphone' => 'N', 'timer_action' => 'NONE', 'timer_action_seconds' => '1', 'timer_action_message' => '', 'agent_clipboard_copy' => 'NONE', 'script_top_dispo' => 'N', 'crm_popup_login' => 'N', 'crm_login_address' => '', 'pause_max_exceptions' => '', 'pause_after_next_call' => 'DISABLED', 'comments_dispo_screen' => 'DISABLED', 'manual_dial_override' => 'NONE', 'status_display_fields' => 'CALLID', 'comments_callback_screen' => 'DISABLED', 'comments_all_tabs' => 'DISABLED', 'dial_prefix' => '', 'manual_dial_prefix' => '',
        'dead_max' => '0', 'dead_max_dispo' => 'DCMX', 'dead_to_dispo' => 'DISABLED', 'customer_gone_seconds' => '30', 'dead_trigger_action' => 'DISABLED',
        'dead_trigger_seconds' => '0', 'dead_trigger_repeat' => 'NO', 'dead_trigger_filename' => '', 'xfer_groups' => '', 'default_xfer_group' => '---NONE---'];

    public function __construct(private readonly CampaignAccess $access) {}

    /**
     * Manual Dial Override: ALLOW_ALL lets every agent of the campaign dial manually, DISABLE_ALL stops them, whatever their own user
     * setting says. manual_dial_off tells the softphone why dialing is off: "campaign" (this override) or "user" (their own setting).
     */
    private static function manualOverride(array $settings): array
    {
        $override = $settings['manual_dial_override'] ?? 'NONE';
        if ($override === 'ALLOW_ALL' || $override === 'DISABLE_ALL') {
            $settings['manual_dial_allowed'] = $override === 'ALLOW_ALL' ? 'Y' : 'N';
        }
        $settings['manual_dial_off'] = ($settings['manual_dial_allowed'] ?? 'Y') !== 'N' ? '' : ($override === 'DISABLE_ALL' ? 'campaign' : 'user');

        return $settings;
    }

    /**
     * The campaign whose VICIdial settings drive the member's softphone: the first live campaign they are assigned to
     * (top-level campaigns first). Only a campaign saved on the VICIdial screens has settings; otherwise, and for a Super
     * Admin, settings is null and the softphone keeps its usual behaviour.
     *
     * @return array{campaign: array{id: int, name: string}|null, settings: array<string, string>|null}
     */
    public function effective(User $user, int $organization): array
    {
        $result = $this->campaignOnly($user, $organization);
        $own = $user->isSuperAdmin() ? null : (DB::table('users')->where('id', $user->id)->value('vicidial'));
        $own = is_string($own) ? (json_decode($own, true) ?: null) : null;
        if ($own === null) {
            return $result['settings'] === null ? $result : ['campaign' => $result['campaign'], 'settings' => self::manualOverride($result['settings'])];
        }
        // The member's own VICIdial user screen: their switches, and overrides that win over the campaign.
        $mine = $own['settings'] ?? [];
        $catalog = [];
        foreach (json_decode((string) file_get_contents(resource_path('user-vicidial.json')), true)['sections'] as $section) {
            foreach ($section['fields'] as $field) {
                $catalog[$field['key']] = (string) $field['default'];
            }
        }
        $value = fn (string $key): string => (string) ($mine[$key] ?? $catalog[$key] ?? '');
        $settings = $result['settings'] ?? self::NEUTRAL;
        if (preg_match('/^\d+$/D', $value('wrapup_seconds_override')) === 1) {
            $settings['wrapup_seconds'] = $value('wrapup_seconds_override');
        }
        if (preg_match('/^\d+$/D', $value('ready_max_logout')) === 1) {
            $settings['ready_max_logout'] = $value('ready_max_logout');
        }
        // Agent Call Log View Override: Y shows the call log, N hides it, whatever the campaign says.
        if (in_array($value('agent_call_log_view_override'), ['Y', 'N'], true)) {
            $settings['hide_call_log_info'] = $value('agent_call_log_view_override') === 'N' ? 'Y' : 'N';
        }
        foreach (['manual_dial_filter', 'hide_call_log_info'] as $key) {
            if ($value($key) !== '' && $value($key) !== 'DISABLED') {
                $settings[$key] = $value($key);
            }
        }
        if ($value('scheduled_callbacks') === '0') {
            $settings['scheduled_callbacks'] = 'N';
        }
        // Agent-Only Callbacks 0 means this agent's callbacks are always for anyone; Next-Dial My Callbacks can be set per user.
        $settings['agent_only_callbacks_allowed'] = $value('agentonly_callbacks') === '1' ? 'Y' : 'N';
        if (in_array($value('next_dial_my_callbacks'), ['ENABLED', 'DISABLED'], true)) {
            $settings['next_dial_my_callbacks'] = $value('next_dial_my_callbacks');
        }
        $settings['hotkeys_active'] = $value('hotkeys_active') === '1' ? 'Y' : 'N';
        $settings['manual_dial_allowed'] = $value('agentcall_manual') === '0' ? 'N' : 'Y';
        $settings['transfers_allowed'] = $value('vicidial_transfers') === '0' ? 'N' : 'Y';
        $settings['recording_allowed'] = $value('vicidial_recording') === '0' ? 'N' : ($settings['recording_allowed'] ?? 'Y');

        return ['campaign' => $result['campaign'], 'settings' => self::manualOverride($settings)];
    }

    /** The effective settings, or today's defaults when nothing is set up for the member. @return array<string, string> */
    public function orDefaults(User $user, int $organization): array
    {
        return $this->effective($user, $organization)['settings'] ?? self::NEUTRAL;
    }

    /** Whether the member's VICIdial user screen allows manual dialing, transfers or recording control. */
    public function allows(User $user, int $organization, string $what): bool
    {
        $settings = $this->effective($user, $organization)['settings'];

        return ($settings[$what.'_allowed'] ?? 'Y') !== 'N';
    }

    /**
     * Everything the lead queue needs about the member's campaign: its id, all VICIdial screen settings (with the screen's
     * defaults) and the sub-screen tables. Null when the member has no campaign or it was never saved on the VICIdial screens.
     *
     * @return array{campaign_id: int, settings: array<string, string>, tables: array<string, list<array<string, string>>>}|null
     */
    public function engine(User $user, int $organization): ?array
    {
        $row = $this->campaignRow($user, $organization);
        $options = $row === null ? [] : (json_decode((string) $row->options, true) ?: []);
        if ($row === null || ! is_array($options['vicidial'] ?? null)) {
            return null;
        }
        $settings = [];
        foreach (json_decode((string) file_get_contents(resource_path('campaign-vicidial.json')), true)['sections'] as $section) {
            foreach ($section['fields'] as $field) {
                $settings[$field['key']] = (string) ($options['vicidial'][$field['key']] ?? $field['default']);
            }
        }

        return ['campaign_id' => (int) $row->id, 'settings' => $settings, 'tables' => $options['vicidial_tables'] ?? []];
    }

    private function campaignRow(User $user, int $organization): ?object
    {
        $ids = $this->access->ids($user, $organization);
        if ($ids === null || $ids === []) {
            return null;
        }

        return DB::table('campaigns as c')
            ->leftJoin('campaign_configuration_versions as v', fn ($join) => $join->on('v.registry_id', '=', 'c.id')->on('v.version', '=', 'c.current_version'))
            ->leftJoin('campaign_version_options as o', 'o.version_id', '=', 'v.id')
            ->where('c.organization_id', $organization)->whereNull('c.archived_at')->whereIn('c.id', $ids)
            ->orderByRaw('c.parent_id is not null')->orderBy('c.id')->first(['c.id', 'c.name', 'c.parent_id', 'o.options']);
    }

    /** The VICIdial settings and sub-screen tables of one campaign (null when it was never saved on the VICIdial screens). */
    private function saved(int $organization, int $campaign): ?array
    {
        $options = $this->options($organization, $campaign);

        return is_array($options['vicidial'] ?? null) ? ['settings' => $options['vicidial'], 'tables' => $options['vicidial_tables'] ?? []] : null;
    }

    /** @return array<string, mixed> the campaign's current options (its VICIdial settings and the dialer options some of them drive) */
    private function options(int $organization, int $campaign): array
    {
        $row = DB::table('campaigns as c')
            ->leftJoin('campaign_configuration_versions as v', fn ($join) => $join->on('v.registry_id', '=', 'c.id')->on('v.version', '=', 'c.current_version'))
            ->leftJoin('campaign_version_options as o', 'o.version_id', '=', 'v.id')
            ->where('c.organization_id', $organization)->where('c.id', $campaign)->first(['o.options']);
        $options = $row === null ? [] : json_decode((string) $row->options, true);

        return is_array($options) ? $options : [];
    }

    /**
     * The campaign's Dial Method and Auto Dial Level as its campaign screen shows them. Both are also kept as the dialer options
     * dial_mode and dial_level (which the assistant and the campaign list change); the screen shows the option when the two differ.
     *
     * The Campaign CID is kept the same way (VICIdial's campaign_cid and the dialer option caller_number).
     *
     * @return array{method: string, level: float, cid: string}
     */
    public function dialing(int $organization, int $campaign): array
    {
        $options = $this->options($organization, $campaign);
        $own = is_array($options['vicidial'] ?? null) ? $options['vicidial'] : [];
        $toMode = ['MANUAL' => 'Manual', 'RATIO' => 'Ratio', 'ADAPT_HARD_LIMIT' => 'Ratio', 'ADAPT_TAPERED' => 'Ratio', 'ADAPT_AVERAGE' => 'Ratio', 'INBOUND_MAN' => 'Inbound'];
        $fromMode = ['Manual' => 'MANUAL', 'Preview' => 'MANUAL', 'Ratio' => 'RATIO', 'Press-1' => 'RATIO', 'Blended' => 'INBOUND_MAN', 'Inbound' => 'INBOUND_MAN'];
        $method = isset($own['dial_method']) ? strtoupper((string) $own['dial_method']) : null;
        $mode = $options['dial_mode'] ?? null;
        if (is_string($mode) && ($method === null || ($toMode[$method] ?? null) !== $mode) && isset($fromMode[$mode])) {
            $method = $fromMode[$mode];
        }
        $level = isset($own['auto_dial_level']) && is_numeric($own['auto_dial_level']) ? (float) $own['auto_dial_level'] : null;
        $core = $options['dial_level'] ?? null;
        if (is_int($core) || is_float($core)) {
            $level = $level !== null && abs(min(100, max(0, $level)) - (float) $core) < 0.0001 ? $level : (float) $core;
        }

        $cid = (string) ($own['campaign_cid'] ?? '');
        if (is_string($options['caller_number'] ?? null) && $options['caller_number'] !== substr($cid, 0, 64)) {
            $cid = $options['caller_number'];
        }

        return ['method' => $method ?? 'MANUAL', 'level' => max(0.0, min(100.0, $level ?? 0.0)), 'cid' => preg_replace('/\D/', '', $cid) ?? ''];
    }

    /**
     * Whether the campaign is Active as its campaign screen shows it: VICIdial's Active (Y/N), also kept as the option
     * requested_status (Active, Paused...; the option wins when the two differ). A campaign that never set either is active.
     */
    public function active(int $organization, int $campaign): bool
    {
        $options = $this->options($organization, $campaign);
        $own = $options['vicidial']['active'] ?? null;
        $core = $options['requested_status'] ?? null;
        if (is_string($core) && $core !== '' && ($own === null || ($own === 'N' ? 'Paused' : 'Active') !== $core)) {
            return $core === 'Active';
        }

        return $own !== 'N';
    }

    /**
     * The campaign's Minimum Hopper Level as its campaign screen shows it (VICIdial's hopper_level, also kept as the dialer option
     * hopper_target; the option wins when the two differ), between 1 and 3000.
     */
    public function hopperLevel(int $organization, int $campaign): int
    {
        $options = $this->options($organization, $campaign);
        $own = $options['vicidial']['hopper_level'] ?? null;
        $level = is_numeric($own) ? (int) $own : 1;
        $core = $options['hopper_target'] ?? null;
        if (is_int($core) && $core !== $level) {
            $level = $core;
        }

        return max(1, min(\App\Modules\Dialing\DialHopper::MAX_LEVEL, $level));
    }

    /** @return array<string, string> every VICIdial setting of one campaign with the screen's defaults for what was never saved */
    public function forCampaign(int $organization, int $campaign): array
    {
        $saved = $this->saved($organization, $campaign)['settings'] ?? [];
        $settings = [];
        foreach (json_decode((string) file_get_contents(resource_path('campaign-vicidial.json')), true)['sections'] as $section) {
            foreach ($section['fields'] as $field) {
                $settings[$field['key']] = (string) ($saved[$field['key']] ?? $field['default']);
            }
        }

        return $settings;
    }

    /**
     * One campaign's VICIdial settings (with the screen's defaults) and its sub-screen tables (Lead Recycle, List Mix...), for the
     * auto dialer.
     *
     * @return array{settings: array<string, string>, tables: array<string, list<array<string, mixed>>>}
     */
    public function campaignEngine(int $organization, int $campaign): array
    {
        $tables = $this->saved($organization, $campaign)['tables'] ?? [];

        return ['settings' => $this->forCampaign($organization, $campaign), 'tables' => is_array($tables) ? $tables : []];
    }

    /** @return array<string, string> status code => name: the system statuses and the campaign's own */
    public function statusNames(int $organization, ?int $campaign): array
    {
        $names = [];
        foreach (json_decode((string) file_get_contents(resource_path('campaign-vicidial-tables.json')), true)['system_statuses'] as $row) {
            $names[$row['status']] = $row['status_name'];
        }
        foreach ($campaign === null ? [] : ($this->saved($organization, $campaign)['tables']['statuses'] ?? []) as $row) {
            $names[strtoupper((string) $row['status'])] = (string) ($row['status_name'] ?? '');
        }

        return $names;
    }

    /** @return list<string> the campaign's Dial Statuses (NEW when none are set) */
    public function dialStatuses(int $organization, int $campaign): array
    {
        $statuses = [];
        foreach (preg_split('/\s+/', trim((string) ($this->saved($organization, $campaign)['settings']['dial_statuses'] ?? 'NEW -'))) ?: [] as $token) {
            if ($token === '-') {
                break;
            }
            if ($token !== '') {
                $statuses[] = strtoupper($token);
            }
        }

        return $statuses === [] ? ['NEW'] : $statuses;
    }

    /** @return array{campaign: array{id: int, name: string}|null, settings: array<string, string>|null} */
    private function campaignOnly(User $user, int $organization): array
    {
        $row = $this->campaignRow($user, $organization);
        if ($row === null) {
            return ['campaign' => null, 'settings' => null];
        }
        $saved = (json_decode((string) $row->options, true) ?: [])['vicidial'] ?? null;
        $campaign = ['id' => (int) $row->id, 'name' => (string) $row->name];
        if (! is_array($saved)) {
            return ['campaign' => $campaign, 'settings' => null];
        }
        $defaults = [];
        foreach (json_decode((string) file_get_contents(resource_path('campaign-vicidial.json')), true)['sections'] as $section) {
            foreach ($section['fields'] as $field) {
                $defaults[$field['key']] = (string) $field['default'];
            }
        }
        $settings = [];
        foreach (self::AGENT_KEYS as $key) {
            $settings[$key] = (string) ($saved[$key] ?? $defaults[$key] ?? '');
        }
        // A user group (a group inside a campaign) follows its campaign's Manual Dial Override unless the group sets its own.
        if ($row->parent_id !== null && $settings['manual_dial_override'] === 'NONE') {
            $parent = $this->saved($organization, (int) $row->parent_id)['settings'] ?? [];
            $settings['manual_dial_override'] = (string) ($parent['manual_dial_override'] ?? 'NONE');
        }
        // Campaign Recording NEVER: nobody on this campaign controls (or starts) recordings.
        $settings += ['hotkeys_active' => 'Y', 'manual_dial_allowed' => 'Y', 'transfers_allowed' => 'Y', 'recording_allowed' => $settings['campaign_recording'] === 'NEVER' ? 'N' : 'Y', 'agent_only_callbacks_allowed' => 'N'];

        return ['campaign' => $campaign, 'settings' => $settings];
    }

    /**
     * The digits VICIdial puts in front of a manual call: the Manual Dial Prefix, else the campaign's Dial Prefix.
     * "9" is the screen's untouched default, not a choice, so it adds nothing (existing campaigns keep dialing as before).
     *
     * @param array<string, string> $settings the effective settings
     */
    public static function dialPrefix(array $settings): string
    {
        $manual = preg_replace('/[^0-9*#]/', '', (string) ($settings['manual_dial_prefix'] ?? '')) ?? '';
        if ($manual !== '') {
            return $manual;
        }
        $prefix = preg_replace('/[^0-9*#]/', '', (string) ($settings['dial_prefix'] ?? '')) ?? '';

        return $prefix === '9' ? '' : $prefix;
    }

    /** @return list<array<string, mixed>> the published options of each live campaign the member can use */
    public function forMember(User $user, int $organization): array
    {
        $ids = $this->access->ids($user, $organization);
        $query = DB::table('campaigns as c')
            ->join('campaign_configuration_versions as v', fn ($join) => $join->on('v.registry_id', '=', 'c.id')->on('v.version', '=', 'c.current_version'))
            ->join('campaign_version_options as o', 'o.version_id', '=', 'v.id')
            ->where('c.organization_id', $organization)->whereNull('c.archived_at');
        if ($ids !== null) {
            $query->whereIn('c.id', $ids ?: [0]);
        }

        return $query->pluck('o.options')->map(fn ($json): array => json_decode((string) $json, true) ?: [])->all();
    }

    /**
     * Manual Dial Filter: with a CAMPLISTS option the member may only dial numbers found in the lead lists linked to
     * their campaign (or its groups). Returns why a number is refused, or null when it may be dialed. Do Not Call and
     * suppressed numbers are always refused elsewhere, whatever this setting says.
     */
    public function manualDialRefusal(User $user, int $organization, string $destination): ?string
    {
        $effective = $this->effective($user, $organization);
        $s = $effective['settings'];
        if ($s === null) {
            return null;
        }
        if (($s['manual_dial_allowed'] ?? 'Y') === 'N') {
            return ($s['manual_dial_off'] ?? '') === 'campaign' ? 'Manual dialing is turned off for your campaign.' : 'Manual dialing is turned off for your account.';
        }
        $digits = preg_replace('/\D/', '', $destination) ?? '';
        $national = strlen($digits) === 11 && $digits[0] === '1' ? substr($digits, 1) : $digits;
        $spellings = array_values(array_unique([$destination, $digits, '+'.$digits, $national, '1'.$national]));
        // Campaign DNC: the campaign's own list and the list of the "other campaign" are never dialed by hand either.
        if ($effective['campaign'] !== null && isset(\App\Modules\Compliance\DncNumbers::forCampaign($organization, $effective['campaign']['id'], $s)[\App\Modules\Compliance\DncNumbers::normalize($destination) ?? ''])) {
            return 'This number is on the campaign\'s Do Not Call list.';
        }
        if (str_contains($s['manual_dial_filter'], 'CAMPLISTS')) {
            $lists = $effective['campaign'] === null ? [] : $this->campaignLists($organization, $effective['campaign']['id']);
            $found = $lists !== [] && DB::table('lead_records')->where('organization_id', $organization)->whereNull('deleted_at')->whereIn('list_id', $lists)
                ->whereIn(DB::raw("attributes->>'phone_number'"), $spellings)->exists();
            if (! $found) {
                return 'This number is not in the lead lists of your campaign.';
            }
        }
        // Manual Call Time Check: the number's local time (its lead's state, else the workspace's zone) must be inside the campaign's call time.
        if ($s['manual_dial_call_time_check'] === 'ENABLED') {
            $state = DB::table('lead_records')->where('organization_id', $organization)->whereNull('deleted_at')
                ->whereIn(DB::raw("attributes->>'phone_number'"), $spellings)->value(DB::raw("attributes->>'state'"));
            if (! app(\App\Modules\CallTimes\CallTimeSchedule::class)->open($organization, $s['local_call_time'], is_string($state) ? $state : null, \Carbon\CarbonImmutable::now()->utc(), \App\Modules\CallTimes\CallTimeSchedule::organizationZone($organization))) {
                return 'This number is outside the campaign\'s call time right now.';
            }
        }
        // Daily Call Limit Manual: with a restricting mode, a number already dialed the daily limit today is refused.
        $limit = (int) $s['daily_call_count_limit'];
        if ($limit > 0 && in_array($s['daily_limit_manual'], ['RESTRICT_ONLY', 'COUNT_AND_RESTRICT'], true)) {
            $today = DB::table('call_control_actions')->where('organization_id', $organization)->where('operation', 'click-to-call')
                ->where('created_at', '>=', \Carbon\CarbonImmutable::now()->startOfDay())->whereIn(DB::raw("parameters->>'destination'"), $spellings)->count();
            if ($today >= $limit) {
                return 'This number has already been dialed '.$limit.' times today.';
            }
        }

        return null;
    }

    /** @return list<int> the live lead lists linked to a campaign or one of its groups (either way a list can be linked) */
    public function campaignLists(int $organization, int $campaign): array
    {
        $campaigns = DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')
            ->where(fn ($q) => $q->where('id', $campaign)->orWhere('parent_id', $campaign))->pluck('id')->all() ?: [0];
        $linked = DB::table('configuration_records')->where('organization_id', $organization)->where('kind', 'list-preferences')->whereNull('deleted_at')
            ->whereIn(DB::raw("(fields->>'campaign_id')::bigint"), $campaigns)->pluck('name')->map(fn ($id): int => (int) $id);
        $own = DB::table('lead_lists')->where('organization_id', $organization)->whereIn(DB::raw("(fields->>'campaign_id')::bigint"), $campaigns)->pluck('id');

        return DB::table('lead_lists')->where('organization_id', $organization)->whereNull('deleted_at')
            ->whereIn('id', $linked->merge($own)->unique()->all() ?: [0])->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * What the agent screen shows for the member's campaign: today's calls and talk time (Agent Screen Time Display),
     * calls waiting in queue (Agent Display Queue Count) and the leads in the campaign's lists (Agent Display Dialable
     * Leads). A part the campaign does not show is null.
     *
     * @return array{calls_today: int|null, talk_seconds_today: int|null, average_talk_seconds: int|null, queue_count: int|null, dialable_leads: int|null}
     */
    public function agentStats(User $user, int $organization): array
    {
        $effective = $this->effective($user, $organization);
        $settings = $effective['settings'];
        $stats = ['calls_today' => null, 'talk_seconds_today' => null, 'average_talk_seconds' => null, 'queue_count' => null, 'dialable_leads' => null];
        if ($settings === null) {
            return $stats;
        }
        $time = $settings['agent_screen_time_display'];
        if ($time !== 'DISABLED') {
            $today = DB::table('softphone_calls')->where('organization_id', $organization)->where('user_id', $user->id)
                ->where('started_at', '>=', now()->startOfDay())->selectRaw('count(*) as calls, coalesce(sum(duration_seconds), 0) as talk')->first();
            $stats['calls_today'] = (int) $today->calls;
            $stats['talk_seconds_today'] = (int) $today->talk;
            if ($time !== 'ENABLED_BASIC' && $time !== 'ENABLED_BASIC_RANGE') {
                $stats['average_talk_seconds'] = $today->calls > 0 ? intdiv((int) $today->talk, (int) $today->calls) : 0;
            }
        }
        if ($settings['display_queue_count'] === 'Y') {
            $fresh = now()->subSeconds(90);
            $stats['queue_count'] = DB::table('call_records as r')->where('r.organization_id', $organization)->where('r.direction', 'inbound')
                ->where('r.state', 'active')->whereNotNull('r.queue_code')->where('r.last_event_at', '>=', $fresh)
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('call_legs as l')->whereColumn('l.call_id', 'r.id')->whereNotNull('l.answered_at'))
                ->count();
        }
        if ($settings['agent_display_dialable_leads'] === 'Y') {
            $lists = $effective['campaign'] === null ? [] : $this->campaignLists($organization, $effective['campaign']['id']);
            $queue = app(\App\Modules\Agents\LeadQueue::class);
            // With the campaign's lead rules (Dial Statuses, Lead Recycle, call limits) this is the real dialable count.
            $stats['dialable_leads'] = $queue->applies($user, $organization)
                ? $queue->dialable($user, $organization, $this->access->ids($user, $organization))
                : ($lists === [] ? 0 : DB::table('lead_records')->where('organization_id', $organization)->whereNull('deleted_at')->whereIn('list_id', $lists)->count());
        }

        return $stats;
    }

    /**
     * The pause codes offered to the member, and whether choosing one is required ("Agent Pause Codes Active" FORCE).
     *
     * @return array{codes: list<array{code: string, name: string}>, required: bool}
     */
    public function pauseCodes(User $user, int $organization): array
    {
        $codes = [];
        $required = false;
        foreach ($this->forMember($user, $organization) as $options) {
            $mode = $options['vicidial']['agent_pause_codes_active'] ?? 'N';
            if ($mode === 'N') {
                continue;
            }
            $required = $required || $mode === 'FORCE';
            foreach ($options['vicidial_tables']['pause_codes'] ?? [] as $row) {
                $code = (string) ($row['pause_code'] ?? '');
                if ($code !== '' && ! isset($codes[strtoupper($code)])) {
                    $codes[strtoupper($code)] = ['code' => $code, 'name' => (string) ($row['pause_code_name'] ?? $code)];
                }
            }
        }

        return ['codes' => array_values($codes), 'required' => $required && $codes !== []];
    }
}
