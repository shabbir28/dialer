<?php

declare(strict_types=1);

namespace App\Modules\Scripts;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;

/**
 * Fills a script's --A--field--B-- placeholders with the lead's, the list's, the campaign's and the agent's values.
 * Values are HTML-escaped: lead data is untrusted and a script is shown as HTML.
 */
final class ScriptRenderer
{
    /** The variables a script may use, as VICIdial's field list offers them (those this workspace can fill). */
    public const VARIABLES = [
        'fullname', 'vendor_lead_code', 'source_id', 'list_id', 'list_name', 'phone_code', 'phone_number', 'title', 'first_name', 'middle_initial', 'last_name',
        'address1', 'address2', 'address3', 'city', 'state', 'province', 'postal_code', 'country_code', 'gender', 'date_of_birth', 'alt_phone', 'email',
        'security_phrase', 'comments', 'lead_id', 'campaign', 'phone_login', 'user_group', 'SQLdate', 'epoch', 'rank', 'owner', 'called_count', 'agent_email',
    ];

    public function render(string $text, array $values): string
    {
        return preg_replace_callback('/--A--([A-Za-z0-9_]{1,40})--B--/', fn (array $m): string => htmlspecialchars((string) ($values[$m[1]] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $text) ?? $text;
    }

    /** @return array<string, string|int> */
    public function values(int $organization, User $agent, ?int $leadId, ?string $campaign = null): array
    {
        $values = ['fullname' => $agent->name, 'agent_email' => $agent->email, 'phone_login' => '', 'campaign' => (string) $campaign,
            'SQLdate' => now()->toDateTimeString(), 'epoch' => now()->timestamp, 'user_group' => (string) (DB::table('organization_memberships as m')
                ->leftJoin('organization_teams as t', 't.id', '=', 'm.team_id')->where('m.organization_id', $organization)->where('m.user_id', $agent->id)->value('t.name') ?? '')];
        if ($leadId === null) {
            return $values;
        }
        $lead = DB::table('lead_records as r')->join('lead_lists as l', 'l.id', '=', 'r.list_id')
            ->where('r.organization_id', $organization)->where('r.id', $leadId)->first(['r.id', 'r.list_id', 'r.attributes', 'l.name as list_name']);
        if ($lead === null) {
            return $values;
        }
        $attributes = json_decode((string) $lead->attributes, true) ?: [];
        foreach (self::VARIABLES as $key) {
            if (isset($attributes[$key]) && is_scalar($attributes[$key])) {
                $values[$key] = (string) $attributes[$key];
            }
        }
        $digits = preg_replace('/\D/', '', (string) ($attributes['phone_number'] ?? '')) ?? '';

        return $values + ['lead_id' => (string) $lead->id, 'list_id' => (string) $lead->list_id, 'list_name' => (string) $lead->list_name,
            'rank' => (string) ($attributes['rank'] ?? '0'), 'owner' => (string) ($attributes['owner'] ?? ''),
            'called_count' => (string) ($digits === '' ? 0 : DB::table('softphone_calls')->where('organization_id', $organization)->where('direction', 'outbound')
                ->whereRaw("right(regexp_replace(number, '[^0-9]', '', 'g'), 10) = ?", [substr($digits, -10)])->count())];
    }
}
