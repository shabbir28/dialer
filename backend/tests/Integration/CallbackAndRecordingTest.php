<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

final class CallbackAndRecordingTest extends WorkspaceTestCase
{
    private function simulatedCall(int $org): int
    {
        return DB::table('call_records')->insertGetId(['organization_id'=>$org,'correlation_id'=>'mock-local','last_event_at'=>now()]);
    }

    public function test_callback_cancellation_optout_and_history_are_scoped_and_atomic(): void
    {
        [$owner,$org]=$this->member();
        [$other,$foreign]=$this->member();
        $this->asMember($owner);
        $base='/api/v1/organizations/'.$org->id.'/';
        $list=$this->postJson($base.'lead-lists',['name'=>'Callbacks'])->assertCreated()->json('data.id');
        $lead=$this->postJson($base.'lead-lists/'.$list.'/records',['subject_ref'=>'sub_callback','provenance'=>'lab'])->assertCreated()->json('data.id');
        $call=$this->simulatedCall($org->id);
        $id=$this->postJson($base.'callbacks',['lead_id'=>$lead,'requested_at'=>now()->addDay()->toISOString(),'timezone'=>'Asia/Karachi'])
            ->assertCreated()->assertJsonPath('data.eligibility.reason','missing_evidence')->json('data.id');
        $cat=$this->postJson($base.'disposition-categories',['name'=>'Opt out','effect'=>'opt_out'])->assertCreated()->json('data.id');
        $this->getJson($base.'disposition-categories')->assertOk()->assertJsonPath('data.0.id',$cat)
            ->assertJsonPath('data.0.effect','opt_out');
        $record=['lead_id'=>$lead,'call_id'=>$call,'category_id'=>$cat];
        $this->postJson($base.'dispositions',[...$record,'call_id'=>$this->simulatedCall($foreign->id)])->assertNotFound();
        $this->assertDatabaseMissing('contact_suppressions',['organization_id'=>$org->id,'subject_ref'=>'sub_callback']);
        $this->postJson($base.'dispositions',$record)->assertCreated()->assertJsonPath('data.effect','opt_out');
        $this->postJson($base.'dispositions',$record)->assertCreated();
        $this->getJson($base.'dispositions')->assertJsonPath('meta.total',1);
        // The optional window is half open, needs both ends and rejects other date shapes.
        $this->getJson($base.'dispositions?from=2000-01-01T00:00:00Z&to=2100-01-01T00:00:00Z')->assertOk()->assertJsonPath('meta.total',1);
        $this->getJson($base.'dispositions?from=2000-01-01T00:00:00Z&to=2000-01-02T00:00:00Z')->assertOk()->assertJsonPath('meta.total',0);
        $this->getJson($base.'dispositions?from=2000-01-01T00:00:00Z')->assertUnprocessable();
        $this->getJson($base.'dispositions?from=2000-01-02T00:00:00Z&to=2000-01-01T00:00:00Z')->assertUnprocessable();
        $this->getJson($base.'dispositions?from=yesterday&to=today')->assertUnprocessable();
        foreach (['callbacks','compliance/consents','compliance/retention-review','reports/exports'] as $list) {
            $this->getJson($base.$list.'?from=2000-01-01T00:00:00Z&to=2000-01-02T00:00:00Z')->assertOk()->assertJsonPath('meta.total',0);
        }
        $this->getJson($base.'callbacks')->assertJsonPath('data.0.eligibility.reason','suppressed');
        $this->postJson($base.'callbacks/'.$id.'/cancel')->assertOk()->assertJsonPath('data.scope','callback');
        $this->assertDatabaseHas('contact_suppressions',['organization_id'=>$org->id,'subject_ref'=>'sub_callback','source'=>'disposition']);
        $this->asMember($other);
        $this->getJson($base.'dispositions')->assertNotFound();
        $this->getJson($base.'disposition-categories')->assertNotFound();
    }

    public function test_private_playback_consent_expiry_replay_and_qa_revision_scope(): void
    {
        [$owner,$org]=$this->member();
        [$outsider]=$this->member();
        $this->asMember($owner);
        $base='/api/v1/organizations/'.$org->id.'/';
        $record=$this->postJson($base.'recordings',['call_id'=>$this->simulatedCall($org->id),'subject_ref'=>'sub_media','label'=>'Calibration tone','retain_until'=>now()->addDay()->toISOString()])
            ->assertCreated()->assertJsonMissingPath('data.storage_ref')->json('data.id');
        $this->getJson($base.'recordings')->assertOk()->assertJsonPath('data.0.id',$record)
            ->assertJsonMissingPath('data.0.storage_ref');
        $uri=$base.'recordings/'.$record.'/';
        $this->postJson($uri.'grants')->assertForbidden();
        $consent=$this->postJson($base.'compliance/consents',['subject_ref'=>'sub_media','scope'=>'recording','source'=>'lab','evidence_ref'=>'ev_media','expires_at'=>now()->addDay()->toISOString(),'retention_review_at'=>now()->addWeek()->toISOString()])->assertCreated()->json('data.id');
        $grant=$this->postJson($uri.'grants')->assertOk()->json('data.grant');
        $this->postJson($uri.'playback',['grant'=>$grant])->assertOk()->assertJsonPath('data.media_type','audio/wav');
        $this->postJson($uri.'playback',['grant'=>$grant])->assertForbidden();
        $expired=$this->postJson($uri.'grants')->assertOk()->json('data.grant');
        $this->travel(61)->seconds();
        $this->postJson($uri.'playback',['grant'=>$expired])->assertForbidden();
        $this->travelBack();
        $valid=$this->postJson($uri.'grants')->assertOk()->json('data.grant');
        $this->postJson($base.'compliance/consents/'.$consent.'/revoke')->assertOk();
        $this->postJson($uri.'playback',['grant'=>$valid])->assertForbidden();
        $template=$this->postJson($base.'qa-templates',['name'=>'Review','criteria'=>['clarity','accuracy']])->assertCreated()->json('data.id');
        $this->getJson($base.'qa-templates')->assertOk()->assertJsonPath('data.0.id',$template)
            ->assertJsonPath('data.0.criteria',['clarity','accuracy']);
        $this->postJson($base.'qa-templates',['name'=>'Bad sum','criteria'=>['a','b'],'weights'=>['a'=>60,'b'=>30]])->assertUnprocessable()->assertJsonPath('error.details.weights.0','Weights must add up to 100.');
        $this->postJson($base.'qa-templates',['name'=>'Bad key','criteria'=>['a','b'],'critical'=>['zzz']])->assertUnprocessable();
        $this->postJson($base.'qa-templates',['name'=>'Weighted','criteria'=>['a','b'],'weights'=>['a'=>25,'b'=>75],'critical'=>['b']])
            ->assertCreated()->assertJsonPath('data.critical',['b']);
        $score=['template_id'=>$template,'scores'=>['clarity'=>3,'accuracy'=>4],'base_revision'=>0];
        $this->postJson($uri.'evaluations',$score)->assertCreated()->assertJsonPath('data.revision',1)
            ->assertJsonPath('data.weighted_score',70)->assertJsonPath('data.critical_failed',false);
        $this->postJson($uri.'evaluations',$score)->assertConflict();
        $this->postJson($uri.'evaluations',[...$score,'base_revision'=>1])->assertCreated();
        $this->getJson($uri.'evaluations')->assertOk()->assertJsonPath('meta.total',2);
        $this->asMember($outsider);
        $this->getJson($uri.'evaluations')->assertNotFound();
        $this->getJson($base.'recordings')->assertNotFound();
        $this->getJson($base.'qa-templates')->assertNotFound();
        DB::table('organization_memberships')->insert(['organization_id'=>$org->id,'user_id'=>$outsider->id,'role'=>'viewer']);
        $outsider->platform_role='operator'; $outsider->save();
        $this->asMember($outsider);
        $this->getJson($uri.'evaluations')->assertOk()->assertJsonPath('meta.total',2);
        $this->postJson($uri.'grants')->assertForbidden();
    }
}
