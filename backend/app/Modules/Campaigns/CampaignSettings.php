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
        'dispo_max', 'dispo_max_dispo', 'pause_after_each_call', 'scheduled_callbacks', 'agent_pause_codes_active'];

    public function __construct(private readonly CampaignAccess $access) {}

    /**
     * The campaign whose VICIdial settings drive the member's softphone: the first live campaign they are assigned to
     * (top-level campaigns first). Only a campaign saved on the VICIdial screens has settings; otherwise, and for a Super
     * Admin, settings is null and the softphone keeps its usual behaviour.
     *
     * @return array{campaign: array{id: int, name: string}|null, settings: array<string, string>|null}
     */
    public function effective(User $user, int $organization): array
    {
        $ids = $this->access->ids($user, $organization);
        if ($ids === null || $ids === []) {
            return ['campaign' => null, 'settings' => null];
        }
        $row = DB::table('campaigns as c')
            ->leftJoin('campaign_configuration_versions as v', fn ($join) => $join->on('v.registry_id', '=', 'c.id')->on('v.version', '=', 'c.current_version'))
            ->leftJoin('campaign_version_options as o', 'o.version_id', '=', 'v.id')
            ->where('c.organization_id', $organization)->whereNull('c.archived_at')->whereIn('c.id', $ids)
            ->orderByRaw('c.parent_id is not null')->orderBy('c.id')->first(['c.id', 'c.name', 'o.options']);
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

        return ['campaign' => $campaign, 'settings' => $settings];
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
