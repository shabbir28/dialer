<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;

final class OrganizationRole
{
    public const KIND = 'organization-access-role';
    public const DOMAINS = ['agents','calls','inbound','carriers','routing','dialing','monitoring','leads','compliance','callbacks','recordings','provider','reports','campaigns'];

    public static function grants(): array
    {
        $grants = [];
        foreach (self::DOMAINS as $domain) {
            $grants[] = $domain.'.read';
            $grants[] = $domain.'.manage';
        }
        return $grants;
    }

    public static function limit(User $actor, int $organization): ?array
    {
        // Scope the membership, team and every role to the same tenant.
        $query = DB::table('organization_memberships as membership')
            ->join('configuration_records as role', 'role.organization_id', '=', 'membership.organization_id')
            ->where('membership.organization_id',$organization)->where('membership.user_id',$actor->id)
            ->where('membership.role','<>','owner')->where('role.kind',self::KIND)->whereNull('role.deleted_at')
            ->whereRaw("((role.fields->'members') @> jsonb_build_array(membership.user_id) or (membership.team_id is not null and (role.fields->'groups') @> jsonb_build_array(membership.team_id)))");
        $allowed = null;
        foreach ($query->pluck('role.fields') as $json) {
            $grants = json_decode($json,true,flags:JSON_THROW_ON_ERROR)['grants'];
            $allowed = $allowed === null ? $grants : array_values(array_intersect($allowed,$grants));
        }
        return $allowed;
    }

    public static function present(ConfigurationRecord $row): array
    {
        return ['id'=>$row->id,'name'=>$row->name,'version'=>$row->version,...$row->fields];
    }
}
