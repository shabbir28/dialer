<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OrganizationRoleController
{
    public function __construct(private DirectoryAccess $access) {}

    public function __invoke(OrganizationRoleRequest $r, int $organization, ?int $role=null): JsonResponse
    {
        $rows = ConfigurationRecord::where('organization_id',$organization)->where('kind',OrganizationRole::KIND);
        if ($r->isMethodSafe()) {
            DirectoryAccess::scope($r->user(),$organization,'own');
            return ApiResponse::page($r,$rows->orderBy('name')->orderBy('id')->paginate($r->integer('per_page',25)),OrganizationRole::present(...));
        }
        $data=$this->access->change($r,$organization,'own','access.role.'.strtolower($r->method()),
            function () use ($r,$organization,$role,$rows) {
                $row=$role===null?new ConfigurationRecord():$rows->lockForUpdate()->findOrFail($role);
                if ($role!==null) abort_unless($row->version===$r->integer('expected_version'),409);
                if ($r->isMethod('DELETE')) {
                    $row->delete();
                    return ['id'=>$role];
                }
                $fields=$r->safe()->only(['members','groups','grants']);
                $members=DB::table('organization_memberships as m')->join('users as u','u.id','=','m.user_id')
                    ->where('m.organization_id',$organization)->where('m.role','<>','owner')->where('u.active',true)
                    ->whereIn('m.user_id',$fields['members'])->count();
                if ($members!==count($fields['members'])) throw ValidationException::withMessages(['members'=>['Choose active non-owner members of this organization.']]);
                $groups=DB::table('organization_teams')->where('organization_id',$organization)->whereIn('id',$fields['groups'])->count();
                if ($groups!==count($fields['groups'])) throw ValidationException::withMessages(['groups'=>['Choose groups from this organization.']]);
                foreach ($fields['grants'] as $grant) {
                    if (str_ends_with($grant,'.manage') && !in_array(str_replace('.manage','.read',$grant),$fields['grants'],true)) {
                        throw ValidationException::withMessages(['grants'=>['Managing a module also requires read access.']]);
                    }
                }
                $name=trim($r->validated('name'));
                $duplicate=ConfigurationRecord::where('organization_id',$organization)->where('kind',OrganizationRole::KIND)
                    ->when($role!==null,fn($q)=>$q->where('id','<>',$role))->whereRaw('lower(name) = lower(?)',[$name])->exists();
                if ($duplicate) throw ValidationException::withMessages(['name'=>['A role already uses this name.']]);
                $row->organization_id=$organization;
                $row->kind=OrganizationRole::KIND;
                $row->name=$name;
                $row->fields=$fields;
                $row->version=($row->version??0)+1;
                $row->save();
                return OrganizationRole::present($row);
            });
        return ApiResponse::success($r,$data,$role===null?201:200);
    }
}
