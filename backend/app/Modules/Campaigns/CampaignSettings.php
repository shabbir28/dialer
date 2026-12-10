<?php

declare(strict_types=1);

namespace App\Modules\Campaigns;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;

/** Reads the published settings of the campaigns a member works on (VICIdial screen settings and sub-screen tables). */
final class CampaignSettings
{
    public function __construct(private readonly CampaignAccess $access) {}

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
