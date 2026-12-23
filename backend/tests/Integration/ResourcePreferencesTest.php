<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

final class ResourcePreferencesTest extends WorkspaceTestCase
{
    public function test_extension_import_previews_then_applies_atomically_and_retries(): void
    {
        [$manager,$org]=$this->member();
        [$other]=$this->member();
        $this->asMember($manager);
        $url='/api/v1/organizations/'.$org->id.'/carrier-assets/extensions/import';
        $csv="Code,Name,Status\nLAB_1,\"Desk, A\",Current\nLAB_1,Duplicate,Current\nLAB_2,Retired,Archived";
        $this->postJson($url,['csv'=>$csv,'apply'=>false])->assertOk()->assertJsonPath('data.accepted',1)->assertJsonPath('data.skipped',2);
        $this->assertDatabaseMissing('carrier_assets',['organization_id'=>$org->id,'code'=>'LAB_1']);
        $this->postJson($url,['csv'=>$csv."\nbad,Invalid,Current",'apply'=>true])->assertUnprocessable();
        $this->assertDatabaseMissing('carrier_assets',['organization_id'=>$org->id,'code'=>'LAB_1']);
        $this->postJson($url,['csv'=>$csv,'apply'=>true])->assertOk()->assertJsonPath('data.accepted',1);
        $this->postJson($url,['csv'=>$csv,'apply'=>true])->assertOk()->assertJsonPath('data.skipped',3);
        $this->asMember($other);
        $this->postJson($url,['csv'=>$csv,'apply'=>true])->assertNotFound();
    }

    public function test_custom_fields_are_enforced_for_direct_records_and_csv(): void
    {
        [$admin,$org]=$this->member();
        [$operator]=$this->member('owner','operator');
        DB::table('organization_memberships')->insert(['user_id'=>$operator->id,'organization_id'=>$org->id,'role'=>'manager']);
        $this->asMember($admin);
        $base='/api/v1/organizations/'.$org->id;
        $defs=$base.'/configuration/custom-fields';
        $this->postJson($defs,['name'=>'Source','fields'=>['key'=>'source','type'=>'Text','position'=>1,'read_only'=>'Yes','default_value'=>'Desk']])->assertCreated();
        $this->postJson($defs,['name'=>'Rating','fields'=>['key'=>'rating','type'=>'Choice','position'=>2,'required'=>'Yes','choices'=>"A\nB"]])->assertCreated();
        $id=$this->postJson($base.'/lead-lists',['name'=>'Typed leads','fields'=>['source','rating']])->assertCreated()->json('data.id');
        $this->asMember($operator);
        $leads=$base.'/lead-lists/'.$id;
        $body=['subject_ref'=>'sub_typed','provenance'=>'lab'];
        $this->postJson($leads.'/records',$body)->assertUnprocessable();
        $this->postJson($leads.'/records',$body+['attributes'=>['rating'=>'A','source'=>'Override']])->assertUnprocessable();
        $lead=$this->postJson($leads.'/records',$body+['attributes'=>['rating'=>'B']])->assertCreated()->assertJsonPath('data.attributes.source','Desk')->json('data.id');
        $this->patchJson($leads.'/records/'.$lead,['attributes'=>['rating'=>'A']])->assertOk()->assertJsonPath('data.attributes.source','Desk');
        $csv=['csv'=>"subject_ref,rating\nsub_other,A\nsub_invalid,C",'provenance'=>'lab'];
        foreach (['preview','apply'] as $mode) {
            $this->postJson($leads.'/imports',$csv+['mode'=>$mode])->assertOk()->assertJsonPath('data.accepted',1)
                ->assertJsonPath('data.quarantined.0.reason','invalid_custom_field');
        }
    }

    public function test_suppression_reason_and_blacklist_import_preserve_original_entries(): void
    {
        [$admin,$org]=$this->member();
        $this->asMember($admin);
        $base='/api/v1/organizations/'.$org->id.'/compliance';
        $body=['subjects'=>['sub_sample','sub_sample'],'reason'=>'Test request'];
        $this->postJson($base.'/suppressions/import',$body+['source'=>'operator'])->assertOk()->assertJsonPath('data.duplicates',1);
        $this->postJson($base.'/suppressions/import',[...$body,'reason'=>'Other'])->assertOk()->assertJsonPath('data.added',0);
        $this->getJson($base.'/suppressions')->assertOk()->assertJsonPath('data.0.reason','Test request')->assertJsonPath('data.0.source','operator');
        $this->postJson($base.'/blacklist/import',$body)->assertOk()->assertJsonPath('data.added',1);
        $this->postJson($base.'/blacklist/import',$body)->assertOk()->assertJsonPath('data.duplicates',2);
        $this->postJson($base.'/blacklist/import',[...$body,'subjects'=>['sub_valid','invalid']])->assertUnprocessable();
        $this->getJson('/api/v1/organizations/'.$org->id.'/configuration/blacklist')->assertOk()->assertJsonCount(1,'data')->assertJsonStructure(['data'=>[['recorded_at']]]);
    }

    public function test_a_phone_number_can_be_blacklisted_listed_blocked_and_removed(): void
    {
        [$admin,$org] = $this->member();
        $this->asMember($admin);
        $base='/api/v1/organizations/'.$org->id.'/compliance/blacklist';
        $this->postJson($base.'/import',['subjects'=>['(209) 259-2594','2092592594'],'reason'=>'Asked not to be called'])->assertOk()->assertJsonPath('data.added',1);
        $row=$this->getJson('/api/v1/organizations/'.$org->id.'/configuration/blacklist')->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.fields.subject_ref','12092592594')->json('data.0');
        $this->assertTrue(\App\Modules\Compliance\DncNumbers::contains($org->id,'209-259-2594'));
        $this->assertFalse(\App\Modules\Compliance\DncNumbers::contains($org->id,'2095550000'));
        $this->postJson($base.'/removals',['entries'=>[['id'=>$row['id'],'subject'=>'12092592594','recorded_at'=>$row['recorded_at']]],'reason'=>'Mistake'])->assertOk()->assertJsonPath('data.removed',1);
        $this->assertFalse(\App\Modules\Compliance\DncNumbers::contains($org->id,'2092592594'));
    }

    public function test_lead_settings_are_atomic_versioned_and_scoped(): void
    {
        [$owner,$org] = $this->member();
        [$foreign] = $this->member();
        [$viewer] = $this->member('viewer','auditor');
        DB::table('organization_memberships')->insert(['organization_id'=>$org->id,'user_id'=>$viewer->id,'role'=>'viewer']);
        $this->asMember($owner);
        $lists='/api/v1/organizations/'.$org->id.'/lead-lists';
        $this->postJson($lists,['name'=>'Rollback','settings'=>['opens'=>'09:00']])->assertUnprocessable();
        $this->assertDatabaseMissing('lead_lists',['name'=>'Rollback','organization_id'=>$org->id]);
        $id=$this->postJson($lists,['name'=>'Window','settings'=>['opens'=>'22:00','closes'=>'04:00','timezone'=>'Asia/Karachi','source'=>'fixture']])->assertCreated()->json('data.id');
        $url=$lists.'/'.$id.'/settings';
        $this->getJson($url)->assertOk()->assertJsonPath('data.settings.opens','22:00');
        $update=['expected_version'=>1,'settings'=>['active'=>false,'unit_cost_cents'=>0]];
        $this->putJson($url,$update)->assertOk()->assertJsonPath('data.version',2);
        $this->putJson($url,$update)->assertConflict();
        $this->asMember($foreign);
        $this->getJson($url)->assertNotFound();
        $this->asMember($viewer);
        $this->getJson($url)->assertOk();
        $this->putJson($url,$update)->assertForbidden();
    }

    public function test_inbound_profiles_validate_kind_and_organization_assignments(): void
    {
        [$owner,$org]=$this->member();
        [$other,$foreign]=$this->member();
        $this->asMember($owner);
        $base='/api/v1/organizations/'.$org->id.'/inbound/destinations';
        $queue=$this->postJson($base,['name'=>'Day queue','code'=>'day','kind'=>'queue','settings'=>['press_one'=>true,'strategy'=>'Round robin']])->assertCreated()->json('data.id');
        $this->postJson($base.'/'.$queue.'/approval')->assertOk();
        $agent=DB::table('agent_registrations')->insertGetId(['organization_id'=>$org->id,'name'=>'Day staff','provider_id'=>'synthetic_day']);
        $foreignAgent=DB::table('agent_registrations')->insertGetId(['organization_id'=>$foreign->id,'name'=>'Other staff','provider_id'=>'synthetic_other']);
        $url=$base.'/'.$queue.'/settings';
        foreach ([['agent_ids'=>[$foreignAgent]],['agent_ids'=>[$agent,$agent]],['screen_anonymous'=>true]] as $settings) {
            $this->putJson($url,['expected_version'=>1,'settings'=>$settings])->assertUnprocessable();
        }
        $this->putJson($url,['expected_version'=>1,'settings'=>['agent_ids'=>[$agent],'press_one'=>true,'gate_seconds'=>7]])->assertOk()->assertJsonPath('data.version',2);
        $did=$this->postJson($base,['name'=>'Entry','code'=>'entry','kind'=>'did','settings'=>['queue_id'=>$queue,'screen_anonymous'=>true,'recording'=>'After consent']])->assertCreated()->json('data.id');
        $this->getJson($base.'/'.$did.'/settings')->assertOk()->assertJsonPath('data.settings.queue_id',$queue);
        $this->putJson($base.'/'.$did.'/settings',['expected_version'=>1,'settings'=>['queue_id'=>$did]])->assertUnprocessable();
        $this->asMember($other);
        $this->putJson($url,['expected_version'=>2,'settings'=>[]])->assertNotFound();
    }
}
