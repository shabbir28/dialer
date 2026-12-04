<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

final class LeadTest extends WorkspaceTestCase
{
    public function test_scoped_crud_import_quarantine_and_read_only_comparison(): void
    {
        [$user,$org]=$this->member();
        [$other]=$this->member();
        $this->asMember($user);
        $url='/api/v1/organizations/'.$org->id.'/lead-lists';
        $list=$this->postJson($url,['name'=>'Lab list','fields'=>['region']])->assertCreated()->json('data.id');
        $collection=$url;
        $this->getJson($collection)->assertOk()->assertJsonPath('data.0.id',$list)
            ->assertJsonPath('data.0.fields',['region']);
        $url.='/'.$list;
        $this->patchJson($url,['name'=>'Renamed list'])->assertOk();
        $this->postJson($url.'/records',['subject_ref'=>'sub_direct','provenance'=>'lab','attributes'=>['unknown'=>'value']])->assertUnprocessable();
        $direct=$this->postJson($url.'/records',['subject_ref'=>'sub_direct','provenance'=>'lab','attributes'=>['region'=>'north']])->assertCreated()->json('data.id');
        $search = '/api/v1/organizations/'.$org->id.'/lead-search?q=direct';
        $this->getJson($search)->assertOk()->assertJsonPath('data.0.list_name','Renamed list')->assertJsonPath('data.0.id',$direct);
        $this->patchJson($url.'/records/'.$direct,['attributes'=>['region'=>'south']])->assertOk()->assertJsonPath('data.attributes.region','south');
        DB::table('contact_suppressions')->insert(['organization_id'=>$org->id,'subject_ref'=>'sub_suppressed','source'=>'lab','recorded_at'=>now()]);
        $body=['csv'=>"subject_ref,region\nsub_new,north\nsub_new,north\ninvalid,west\nsub_suppressed,north",'mode'=>'preview','provenance'=>'lab'];
        $this->postJson($url.'/imports',$body)->assertOk()->assertJsonPath('data.accepted',1)->assertJsonPath('data.duplicates',1)->assertJsonCount(2,'data.quarantined');
        $this->getJson($url.'/records')->assertOk()->assertJsonPath('meta.total',1);
        $body['mode']='apply';
        $this->postJson($url.'/imports',$body)->assertOk()->assertJsonPath('data.applied',true);
        $this->postJson($url.'/imports',$body)->assertOk()->assertJsonPath('data.accepted',0);
        $this->getJson($url.'/comparison')->assertOk()->assertJsonPath('data.source','synthetic')->assertJsonPath('data.total_differences',3);
        $this->getJson($url.'/records')->assertOk()->assertJsonPath('meta.total',2);
        $this->asMember($other);
        $this->getJson($search)->assertNotFound();
        $this->getJson($url.'/records')->assertNotFound();
        $this->getJson($url.'/records?include_archived=1')->assertNotFound();
        $this->getJson($collection)->assertNotFound();
        $this->postJson($url.'/imports',$body)->assertNotFound();
        $this->asMember($user);
        $this->deleteJson($url.'/records/'.$direct)->assertOk();
        $this->getJson($search)->assertOk()->assertJsonPath('meta.total',0);
        $this->deleteJson($url)->assertOk();
        $this->getJson($url.'/records')->assertNotFound();
        $this->getJson($url.'/records?include_archived=1')->assertOk();
        $this->getJson($collection.'?include_archived=1')->assertOk()->assertJsonPath('data.0.summary.archived',true);
        $this->assertSoftDeleted('lead_lists',['id'=>$list]);
    }

    public function test_dashboard_only_counts_this_membership(): void
    {
        [$user,$org]=$this->member();
        [$outsider]=$this->member();
        foreach (['calls.fixture_replayed', 'routing.draft_saved'] as $action) {
            \App\Modules\Identity\AuditTrail::recordFor($user->id, $action, 'organization:'.$org->id, $org->id, (string) \Illuminate\Support\Str::uuid());
        }
        $url='/api/v1/organizations/'.$org->id.'/overview';
        $this->asMember($user);
        $this->getJson($url)->assertOk()->assertJsonPath('data.organization.id',$org->id)
            ->assertJsonCount(2,'data.recent_activity')->assertJsonCount(1,'data.recent_changes')
            ->assertJsonPath('data.recent_changes.0.action','routing.draft_saved')->assertJsonPath('data.retention_reviews_due',0)->assertJsonPath('data.metrics.calls',0)->assertJsonCount(7,'data.call_history');
        $this->asMember($outsider);
        $this->getJson($url)->assertNotFound();
    }
}
