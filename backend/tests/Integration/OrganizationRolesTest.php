<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

final class OrganizationRolesTest extends WorkspaceTestCase
{
    public function test_group_and_direct_roles_intersect_with_existing_rights_in_only_one_organization(): void
    {
        [$owner,$org]=$this->member();
        [$manager,$other]=$this->member('owner','operator');
        $this->asMember($owner);
        $base='/api/v1/organizations/'.$org->id;
        $branch=$this->postJson($base.'/branches',['name'=>'Local branch'])->assertCreated()->json('data.id');
        $group=$this->postJson($base.'/teams',['name'=>'Review team','branch_id'=>$branch])->assertCreated()->json('data.id');
        DB::table('organization_memberships')->insert(['user_id'=>$manager->id,'organization_id'=>$org->id,'role'=>'manager','team_id'=>$group]);
        $roles=$base.'/access-roles';
        $profile=['name'=>'Quality desk','grants'=>['leads.read','reports.read'],'members'=>[],'groups'=>[$group]];
        $this->postJson($roles,[...$profile,'grants'=>['identity.users.manage']])->assertUnprocessable();
        $this->postJson($roles,[...$profile,'members'=>[$owner->id]])->assertUnprocessable();
        $id=$this->postJson($roles,$profile)->assertCreated()->json('data.id');
        $this->getJson($roles)->assertOk()->assertJsonPath('data.0.groups.0',$group);
        $direct=[...$profile,'name'=>'Direct access','grants'=>['leads.read','campaigns.read'],'groups'=>[],'members'=>[$manager->id]];
        $second=$this->postJson($roles,$direct)->assertCreated()->json('data.id');
        $this->asMember($manager);
        $this->getJson($base.'/lead-lists')->assertOk();
        $this->postJson($base.'/lead-lists',['name'=>'Blocked'])->assertForbidden();
        $this->getJson($base.'/campaigns')->assertForbidden();
        $this->postJson($base.'/reports/daily',[])->assertForbidden();
        $this->getJson($roles)->assertForbidden();
        $this->getJson('/api/v1/organizations/'.$other->id.'/campaigns')->assertOk();
        $this->asMember($owner);
        $this->deleteJson($roles.'/'.$second,['expected_version'=>1])->assertOk();
        $this->putJson($roles.'/'.$id,[...$profile,'expected_version'=>1,'grants'=>['campaigns.read']])->assertOk()->assertJsonPath('data.version',2);
        $this->putJson($roles.'/'.$id,[...$profile,'expected_version'=>1])->assertConflict();
        $this->asMember($manager);
        $this->getJson($base.'/campaigns')->assertOk();
        $this->getJson($base.'/lead-lists')->assertForbidden();
        $this->asMember($owner);
        $campaign = $this->postJson($base.'/campaigns', [
            'code'=>'ACCESS', 'name'=>'Restricted campaign', 'kind'=>'service',
        ])->assertCreated()->json('data.id');
        $this->putJson($roles.'/'.$id, [
            ...$profile, 'expected_version'=>2, 'grants'=>['leads.read','leads.manage'],
        ])->assertOk();
        $this->asMember($manager);
        $this->postJson($base.'/lead-lists', [
            'name'=>'Unauthorized campaign link', 'settings'=>['campaign_id'=>$campaign],
        ])->assertForbidden();
        $this->assertDatabaseMissing('lead_lists', ['organization_id'=>$org->id,'name'=>'Unauthorized campaign link']);
    }
}
