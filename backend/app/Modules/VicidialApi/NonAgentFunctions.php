<?php

declare(strict_types=1);

namespace App\Modules\VicidialApi;

use App\Modules\Compliance\ContactEligibility;
use App\Modules\Compliance\DncNumbers;
use App\Modules\Leads\LeadBulkImport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Non-Agent API functions (non_agent_api.php of VICIdial). Each public method is one function and returns the reply text.
 * Reads print rows without a SUCCESS line; writes print SUCCESS:/NOTICE:/ERROR: lines like the original.
 */
final class NonAgentFunctions
{
    /** function => [minimum user level, permission, writes] */
    public const REGISTRY = [
        'version' => [0, null, false],
        'users_list' => [7, 'view_reports', false],
        'user_details' => [7, 'view_reports', false],
        'agent_status' => [7, 'view_reports', false],
        'logged_in_agents' => [7, 'view_reports', false],
        'campaigns_list' => [8, 'view_reports', false],
        'list_info' => [8, 'modify_lists', false],
        'lead_search' => [7, 'view_reports', false],
        'lead_all_info' => [7, 'view_reports', false],
        'lead_field_info' => [7, 'modify_leads', false],
        'add_lead' => [8, 'modify_leads', true],
        'update_lead' => [8, 'modify_leads', true],
        'add_dnc_phone' => [8, 'modify_lists', true],
        'delete_dnc_phone' => [8, 'delete_from_dnc', true],
        'check_phone_number' => [8, null, false],
        'phone_number_log' => [7, 'view_reports', false],
    ];

    /** Lead fields a caller may set; everything else is refused instead of being stored silently. */
    private const LEAD_FIELDS = ['vendor_lead_code', 'source_id', 'phone_code', 'title', 'first_name', 'middle_initial', 'last_name', 'address1', 'address2', 'address3', 'city',
        'state', 'province', 'postal_code', 'country_code', 'gender', 'date_of_birth', 'alt_phone', 'email', 'security_phrase', 'comments', 'rank', 'owner'];

    public function __construct(private readonly Request $request) {}

    public function version(ApiCall $call): string
    {
        return 'VERSION: 1.0-dialvora|BUILD: '.config('app.version', '2026-12-29').'|DATE: '.now()->toDateString().'|EPOCH: '.now()->timestamp.'|DST: 0|TZ: 0|TZNOW: '.now()->utc()->format('Y-m-d H:i:s');
    }

    // ---- people ---------------------------------------------------------------------------------------------------

    /** Active, undeleted accounts of the caller's organization at or below the caller's level. */
    private function people(ApiCall $call): \Illuminate\Database\Query\Builder
    {
        return DB::table('users as u')->join('organization_memberships as m', 'm.user_id', '=', 'u.id')
            ->where('m.organization_id', $call->organization())->whereNull('u.deleted_at')
            ->whereRaw('coalesce(u.user_level, 1) <= ?', [max(1, (int) $call->caller->user_level)])
            ->select('u.id', 'u.name', 'u.email', 'u.active', 'u.platform_role', DB::raw('coalesce(u.user_level, 1) as user_level'),
                'm.agent_paused', 'm.agent_pause_code', 'm.agent_call_state', 'm.agent_status_at', 'm.agent_mode');
    }

    private function person(ApiCall $call, string $login): object
    {
        $query = $this->people($call);
        $row = ctype_digit($login) ? (clone $query)->where('u.id', (int) $login)->first() : (clone $query)->whereRaw('lower(u.email) = ?', [strtolower($login)])->first();

        return $row ?? throw $call->fail('USER DOES NOT EXIST', $call->caller->username.'|'.$login);
    }

    public function users_list(ApiCall $call): string
    {
        $rows = $this->people($call)->when($call->has('agent_user'), fn ($q) => $q->whereRaw('lower(u.email) = ?', [strtolower($call->get('agent_user'))]))->orderBy('u.id')->limit(5000)->get();
        if ($rows->isEmpty()) {
            throw $call->fail('NO USERS FOUND', $call->caller->username);
        }

        return ApiTable::render(['user', 'full_name', 'user_group', 'user_level', 'active', 'email'],
            $rows->map(fn ($r): array => [$r->email, $r->name, $r->platform_role, $r->user_level, $r->active ? 'Y' : 'N', $r->email])->all(), $call->get('stage', 'pipe'), $call->yes('header'));
    }

    public function user_details(ApiCall $call): string
    {
        $r = $this->person($call, $call->need('agent_user', 1, 120));

        return ApiTable::render(['user', 'full_name', 'user_group', 'user_level', 'active'], [[$r->email, $r->name, $r->platform_role, $r->user_level, $r->active ? 'Y' : 'N']], $call->get('stage', 'pipe'), $call->yes('header'));
    }

    private function status(object $r, bool $loggedIn): string
    {
        return ! $loggedIn ? '' : match (true) {
            $r->agent_call_state !== null && $r->agent_call_state !== '' && $r->agent_call_state !== 'idle' => 'INCALL',
            (bool) $r->agent_paused => 'PAUSED',
            default => 'READY',
        };
    }

    private function loggedInIds(): array
    {
        return DB::table('sessions')->whereNotNull('user_id')->where('last_activity', '>', now()->subMinutes(3)->timestamp)->distinct()->pluck('user_id')->map(fn ($i): int => (int) $i)->all();
    }

    private function callsToday(ApiCall $call, array $ids): array
    {
        return $ids === [] ? [] : DB::table('softphone_calls')->where('organization_id', $call->organization())->whereIn('user_id', $ids)->where('started_at', '>=', now()->startOfDay())
            ->selectRaw('user_id, count(*) as n')->groupBy('user_id')->pluck('n', 'user_id')->all();
    }

    public function agent_status(ApiCall $call): string
    {
        $r = $this->person($call, $call->need('agent_user', 1, 120));
        $in = in_array((int) $r->id, $this->loggedInIds(), true);
        $count = $this->callsToday($call, [(int) $r->id])[$r->id] ?? 0;
        if (! $in) {
            return ApiTable::render(['status', 'call_id', 'lead_id', 'campaign_id', 'calls_today', 'full_name', 'user_group', 'user_level', 'pause_code', 'real_time_sub_status'],
                [['', '', '', '', $count, $r->name, $r->platform_role, $r->user_level, '', '']], $call->get('stage', 'pipe'), $call->yes('header'));
        }

        return ApiTable::render(['status', 'call_id', 'lead_id', 'campaign_id', 'calls_today', 'full_name', 'user_group', 'user_level', 'pause_code', 'real_time_sub_status'],
            [[$this->status($r, true), '', '', '', $count, $r->name, $r->platform_role, $r->user_level, $r->agent_pause_code, strtoupper((string) $r->agent_call_state)]], $call->get('stage', 'pipe'), $call->yes('header'));
    }

    public function logged_in_agents(ApiCall $call): string
    {
        $ids = $this->loggedInIds();
        $rows = $ids === [] ? collect() : $this->people($call)->whereIn('u.id', $ids)->orderBy('u.id')->get();
        $counts = $this->callsToday($call, $rows->pluck('id')->map(fn ($i): int => (int) $i)->all());
        $sub = $call->yes('show_sub_status');
        $columns = ['user', 'campaign_id', 'session_id', 'status', 'lead_id', 'callerid', 'calls_today', 'full_name', 'user_group', 'user_level', ...($sub ? ['pause_code', 'sub_status'] : [])];

        return ApiTable::render($columns, $rows->map(fn ($r): array => ['' . $r->email, '', '', $this->status($r, true), '', '', $counts[$r->id] ?? 0, $r->name, $r->platform_role, $r->user_level,
            ...($sub ? [$r->agent_pause_code, strtoupper((string) $r->agent_call_state)] : [])])->all(), $call->get('stage', 'pipe'), $call->yes('header'));
    }

    // ---- campaigns and lists --------------------------------------------------------------------------------------

    public function campaigns_list(ApiCall $call): string
    {
        $rows = DB::table('campaigns as c')->leftJoin('campaign_configuration_versions as v', fn ($j) => $j->on('v.registry_id', '=', 'c.id')->on('v.version', '=', 'c.current_version'))
            ->where('c.organization_id', $call->organization())->when($call->has('campaign_id'), fn ($q) => $q->where('c.code', $call->get('campaign_id')))
            ->orderBy('c.id')->select('c.code', 'c.name', 'c.archived_at', 'v.desired_state')->limit(5000)->get();

        return ApiTable::render(['campaign_id', 'campaign_name', 'active', 'user_group', 'dial_method', 'dial_level', 'lead_order', 'dial_statuses', 'dial_timeout', 'dial_prefix', 'manual_dial_prefix', 'three_way_dial_prefix'],
            $rows->map(fn ($r): array => [$r->code, $r->name, $r->archived_at === null && $r->desired_state === 'active' ? 'Y' : 'N', '', '', '', '', '', '', '', '', ''])->all(), $call->get('stage', 'pipe'), $call->yes('header'));
    }

    public function list_info(ApiCall $call): string
    {
        $id = (int) $call->need('list_id', 1, 14);
        $list = DB::table('lead_lists')->where('organization_id', $call->organization())->where('id', $id)->whereNull('deleted_at')->first()
            ?? throw $call->fail('LIST DOES NOT EXIST', $call->caller->username.'|'.$id);
        $row = [$list->id, $list->name, '', 'Y', '', '', '', 0];
        $columns = ['list_id', 'list_name', 'campaign_id', 'active', 'list_changedate', 'list_lastcalldate', 'expiration_date', 'resets_today'];
        if ($call->yes('leads_counts')) {
            $columns[] = 'leads_count';
            $row[] = DB::table('lead_records')->where('organization_id', $call->organization())->where('list_id', $id)->whereNull('deleted_at')->count();
        }

        return ApiTable::render($columns, [$row], $call->get('stage', 'pipe'), $call->yes('header'));
    }

    // ---- leads ----------------------------------------------------------------------------------------------------

    private function leadsQuery(ApiCall $call): \Illuminate\Database\Query\Builder
    {
        return DB::table('lead_records as l')->where('l.organization_id', $call->organization())->whereNull('l.deleted_at');
    }

    /** The digits a phone number is stored as, in every spelling a caller might use. */
    private function spellings(string $phone): array
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        $normal = LeadBulkImport::normalise($digits);

        return array_values(array_unique(array_filter([$digits, $normal, strlen($digits) > 10 ? substr($digits, 1) : null])));
    }

    public function lead_search(ApiCall $call): string
    {
        $limit = min(10000, max(1, (int) $call->get('records', '1000')));
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $call->need('phone_number', 6, 4000)))) as $phone) {
            $ids = $this->leadsQuery($call)->whereIn(DB::raw("l.attributes->>'phone_number'"), $this->spellings($phone))->orderBy('l.id')->limit($limit)->pluck('l.id')->all();
            $out[] = [$phone, count($ids), implode('-', $ids)];
        }

        return ApiTable::render(['search_key', 'records_found', 'lead_ids'], $out, $call->get('stage', 'pipe'), $call->yes('header'));
    }

    private function leadRow(object $lead): array
    {
        $a = (array) json_decode((string) $lead->attributes, true);
        $row = [''];
        foreach (['vendor_lead_code', 'source_id'] as $k) {
            $row[] = $a[$k] ?? '';
        }
        $row[] = $lead->list_id;
        foreach (['phone_code', 'phone_number', 'title', 'first_name', 'middle_initial', 'last_name', 'address1', 'address2', 'address3', 'city', 'state', 'province', 'postal_code', 'country_code',
            'gender', 'date_of_birth', 'alt_phone', 'email', 'security_phrase', 'comments', 'rank', 'owner'] as $k) {
            $row[] = $a[$k] ?? '';
        }
        $row[] = $lead->id;

        return $row;
    }

    private const LEAD_COLUMNS = ['status', 'vendor_lead_code', 'source_id', 'list_id', 'phone_code', 'phone_number', 'title', 'first_name', 'middle_initial', 'last_name', 'address1', 'address2', 'address3',
        'city', 'state', 'province', 'postal_code', 'country_code', 'gender', 'date_of_birth', 'alt_phone', 'email', 'security_phrase', 'comments', 'rank', 'owner', 'lead_id'];

    public function lead_all_info(ApiCall $call): string
    {
        $query = $this->leadsQuery($call)->select('l.id', 'l.list_id', 'l.attributes');
        if ($call->has('lead_id')) {
            $query->where('l.id', (int) $call->get('lead_id'));
        } else {
            $query->whereIn(DB::raw("l.attributes->>'phone_number'"), $this->spellings($call->need('phone_number', 6, 19)))->orderBy('l.id')->limit(1000);
        }
        $rows = $query->get();
        if ($rows->isEmpty()) {
            throw $call->fail('NO MATCHES FOUND IN THE SYSTEM', $call->caller->username.'|'.$call->get('lead_id', $call->get('phone_number')));
        }
        $stage = strtolower($call->get('stage', 'pipe'));

        return ApiTable::render(self::LEAD_COLUMNS, $rows->map(fn ($r): array => $this->leadRow($r))->all(), $stage === 'newline' ? 'pipe' : $stage, $call->yes('header'));
    }

    public function lead_field_info(ApiCall $call): string
    {
        $lead = $this->leadsQuery($call)->where('l.id', (int) $call->need('lead_id', 1, 10))->select('l.id', 'l.attributes')->first()
            ?? throw $call->fail('NO MATCHES FOUND IN THE SYSTEM', $call->caller->username.'|'.$call->get('lead_id'));
        $field = $call->need('field_name', 1, 40);
        $a = (array) json_decode((string) $lead->attributes, true);
        if (! array_key_exists($field, $a)) {
            throw $call->fail('INVALID FIELD NAME', $call->caller->username.'|'.$field);
        }

        return (string) $a[$field];
    }

    /** @return array<string, string> the lead fields found in the request, validated for length */
    private function leadFields(ApiCall $call, ?object $list = null): array
    {
        $declared = $list === null ? [] : (array) json_decode((string) $list->fields, true);
        $out = [];
        foreach ($call->params as $key => $value) {
            if ($value === '' || (! in_array($key, self::LEAD_FIELDS, true) && ! in_array($key, $declared, true))) {
                continue;
            }
            $out[$key] = $value === '--blank--' ? '' : mb_substr(str_replace('+', ' ', $value), 0, 120);
        }
        if (isset($out['state'])) {
            $out['state'] = \App\Modules\Leads\UsStates::normalise($out['state']) ?? '';
        }

        return array_filter($out, fn ($v, $k): bool => $v !== '' || $call->get($k) === '--blank--', ARRAY_FILTER_USE_BOTH);
    }

    public function add_lead(ApiCall $call): string
    {
        $org = $call->organization();
        $digits = LeadBulkImport::localised($call->need('phone_number', 6, 16), $call->get('phone_code', '1'), null);
        if ($digits === null) {
            throw $call->fail('INVALID PHONE NUMBER LENGTH', $call->caller->username.'|'.$call->get('phone_number'));
        }
        $listId = (int) $call->get('list_id', '0');
        $list = $listId < 1 ? null : DB::table('lead_lists')->where('organization_id', $org)->where('id', $listId)->whereNull('deleted_at')->first();
        if ($list === null) {
            throw $call->fail('LIST DOES NOT EXIST', $call->caller->username.'|'.$call->get('list_id'));
        }
        $ref = 'sub_'.substr(hash('sha256', $org.':'.$digits), 0, 24);
        // Fail closed: a suppressed or Do Not Call number is never added, whatever the caller asks for.
        if (ContactEligibility::isSuppressed($org, $ref) || DncNumbers::contains($org, $digits)) {
            throw $call->fail('PHONE NUMBER IS SUPPRESSED OR ON THE DO NOT CALL LIST', $call->caller->username.'|'.$digits);
        }
        $duplicate = strtoupper($call->get('duplicate_check'));
        $existing = DB::table('lead_records')->where('organization_id', $org)->where('subject_ref', $ref)->whereNull('deleted_at');
        if ((clone $existing)->where('list_id', $listId)->exists()) {
            throw $call->fail('DUPLICATE PHONE NUMBER IN LIST', $digits.'|'.$call->caller->username.'|'.$listId);
        }
        if (str_contains($duplicate, 'DUPSYS') && $existing->exists()) {
            throw $call->fail('DUPLICATE PHONE NUMBER IN SYSTEM', $digits.'|'.$call->caller->username);
        }
        $fields = $this->leadFields($call, $list);
        $attributes = ['phone_number' => $digits] + $fields;
        $declared = (array) json_decode((string) $list->fields, true);
        $custom = array_intersect_key($attributes, array_flip($declared));
        if ($custom !== []) {
            $listModel = \App\Modules\Leads\LeadList::query()->findOrFail($listId);
            $attributes = array_diff_key($attributes, $custom) + \App\Modules\Leads\LeadFieldRules::apply(\App\Modules\Leads\LeadFieldRules::forList($listModel), $custom, null, false);
        }
        $id = DB::table('lead_records')->insertGetId(['organization_id' => $org, 'list_id' => $listId, 'subject_ref' => $ref,
            'attributes' => json_encode((object) $attributes, JSON_THROW_ON_ERROR), 'provenance' => 'api']);

        return $call->done('LEAD HAS BEEN ADDED', $digits.'|'.$call->caller->username.'|'.$listId.'|'.$id.'|0');
    }

    public function update_lead(ApiCall $call): string
    {
        $org = $call->organization();
        $query = $this->leadsQuery($call)->select('l.id', 'l.list_id', 'l.attributes');
        if ($call->has('lead_id')) {
            $query->where('l.id', (int) $call->get('lead_id'));
        } elseif ($call->has('phone_number')) {
            $query->whereIn(DB::raw("l.attributes->>'phone_number'"), $this->spellings($call->get('phone_number')));
        } else {
            throw $call->fail('YOU MUST USE ALL REQUIRED FIELDS', $call->caller->username.'|lead_id or phone_number');
        }
        $lead = $query->orderBy('l.id')->first() ?? throw $call->fail('NO MATCHES FOUND IN THE SYSTEM', $call->caller->username);
        if ($call->yes('delete_lead')) {
            DB::table('lead_records')->where('organization_id', $org)->where('id', $lead->id)->update(['deleted_at' => now()]);

            return $call->done('LEAD HAS BEEN DELETED', $call->caller->username.'|'.$lead->id);
        }
        $list = DB::table('lead_lists')->where('id', $lead->list_id)->first();
        $attributes = (array) json_decode((string) $lead->attributes, true);
        $changes = $this->leadFields($call, $list);
        foreach ($changes as $key => $value) {
            if ($value === '') {
                unset($attributes[$key]);
            } else {
                $attributes[$key] = $value;
            }
        }
        if ($call->has('update_phone_number') && $call->yes('update_phone_number')) {
            $new = LeadBulkImport::localised($call->get('phone_number'), $attributes['phone_code'] ?? '1', null);
            $attributes['phone_number'] = $new ?? $attributes['phone_number'];
        }
        DB::table('lead_records')->where('organization_id', $org)->where('id', $lead->id)->update(['attributes' => json_encode((object) $attributes, JSON_THROW_ON_ERROR)]);

        return $call->done('LEAD HAS BEEN UPDATED', $call->caller->username.'|'.$lead->id);
    }

    // ---- do not call ----------------------------------------------------------------------------------------------

    private function dncCampaign(ApiCall $call): ?int
    {
        $campaign = $call->need('campaign_id', 1, 48);
        if ($campaign === 'SYSTEM_INTERNAL') {
            return null;
        }
        $id = DB::table('campaigns')->where('organization_id', $call->organization())->where('code', $campaign)->value('id');

        return $id === null ? throw $call->fail('CAMPAIGN DOES NOT EXIST', $call->caller->username.'|'.$campaign) : (int) $id;
    }

    private function dncPhone(ApiCall $call): string
    {
        return DncNumbers::normalize($call->need('phone_number', 6, 20)) ?? throw $call->fail('PHONE NUMBER IS NOT VALID', $call->caller->username.'|'.$call->get('phone_number'));
    }

    public function add_dnc_phone(ApiCall $call): string
    {
        $campaign = $this->dncCampaign($call);
        $phone = $this->dncPhone($call);
        $exists = DB::table('dnc_numbers')->where('organization_id', $call->organization())->where('phone', $phone)->when($campaign === null, fn ($q) => $q->whereNull('campaign_id'), fn ($q) => $q->where('campaign_id', $campaign))->exists();
        if ($exists) {
            throw $call->fail('DNC NUMBER ALREADY EXISTS', $phone.'|'.$call->get('campaign_id'));
        }
        DB::table('dnc_numbers')->insert(['organization_id' => $call->organization(), 'phone' => $phone, 'campaign_id' => $campaign, 'added_by' => $call->caller->created_by, 'created_at' => now()]);

        return $call->done('DNC NUMBER HAS BEEN ADDED', $phone.'|'.$call->get('campaign_id'));
    }

    public function delete_dnc_phone(ApiCall $call): string
    {
        $campaign = $this->dncCampaign($call);
        $phone = $this->dncPhone($call);
        $deleted = DB::table('dnc_numbers')->where('organization_id', $call->organization())->where('phone', $phone)->when($campaign === null, fn ($q) => $q->whereNull('campaign_id'), fn ($q) => $q->where('campaign_id', $campaign))->delete();
        if ($deleted === 0) {
            throw $call->fail('DNC NUMBER DOES NOT EXIST', $phone.'|'.$call->get('campaign_id'));
        }

        return $call->done('DNC NUMBER HAS BEEN DELETED', $phone.'|'.$call->get('campaign_id'));
    }

    /** Whether a number may be dialed: the same suppression and DNC rules the dialer applies. 1 means dialable. */
    public function check_phone_number(ApiCall $call): string
    {
        $digits = LeadBulkImport::localised($call->need('phone_number', 6, 16), $call->get('phone_code', '1'), null)
            ?? throw $call->fail('INVALID PHONE NUMBER LENGTH', $call->get('phone_number'));
        $org = $call->organization();
        $dnc = $call->yes('dnc_check') && DncNumbers::contains($org, $digits);
        $blocked = $dnc || ContactEligibility::isSuppressed($org, 'sub_'.substr(hash('sha256', $org.':'.$digits), 0, 24));

        return 'PHONE: '.$digits.'|'.($blocked ? '0' : '1').'|'.($dnc ? 'DNC' : ($blocked ? 'SUPPRESSED' : ''));
    }

    public function phone_number_log(ApiCall $call): string
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $call->need('phone_number', 6, 4000)))) as $phone) {
            $calls = DB::table('softphone_calls')->where('organization_id', $call->organization())->whereIn('number', $this->spellings($phone))->orderByDesc('started_at')
                ->limit($call->get('detail', 'ALL') === 'LAST' ? 1 : 1000)->get();
            foreach ($calls as $c) {
                $out[] = [$c->number, $c->started_at, '', $c->duration_seconds, $c->disposition, '', $c->outcome, '', $c->user_id];
            }
        }

        return ApiTable::render(['phone_number', 'call_date', 'list_id', 'length_in_sec', 'lead_status', 'hangup_reason', 'call_status', 'source_id', 'user'], $out, $call->get('stage', 'pipe'), $call->yes('header'));
    }
}
