<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Compliance\Consent;
use Illuminate\Support\Facades\DB;

final class ComplianceTest extends WorkspaceTestCase
{
    public function test_removal_is_audited_scoped_and_can_be_followed_by_a_new_opt_out(): void
    {
        [$owner,$organization] = $this->member();
        [$otherOwner,$other] = $this->member();
        $this->asMember($owner);
        $base = '/api/v1/organizations/'.$organization->id;
        $dnc = $base.'/compliance/suppressions';
        $this->postJson($dnc.'/import',['subjects'=>['sub_remove'],'reason'=>'First request'])->assertOk();
        $active = $this->getJson($dnc)->assertOk()->json('data.0');
        $entry = ['id'=>$active['id'],'subject'=>$active['subject_ref'],'recorded_at'=>$active['recorded_at']];
        $body = ['entries'=>[$entry],'reason'=>'Synthetic review'];
        $this->asMember($otherOwner);
        $this->postJson('/api/v1/organizations/'.$other->id.'/compliance/suppressions/removals',$body)->assertConflict();
        $this->asMember($owner);
        $this->postJson($dnc.'/removals',$body)->assertOk()->assertJsonPath('data.removed',1);
        $this->getJson($dnc.'/removals')->assertOk()->assertJsonPath('data.0.actor_id',$owner->id)->assertJsonPath('data.0.reason','Synthetic review');
        $this->getJson($dnc)->assertOk()->assertJsonPath('meta.total',0);
        $contact = ['subject_ref'=>'sub_remove','scope'=>'outbound'];
        $this->postJson($base.'/compliance/eligibility',$contact)->assertOk()->assertJsonPath('data.eligible',false)->assertJsonPath('data.reason','missing_evidence');
        $this->travel(5)->seconds();
        $this->postJson($dnc.'/import',['subjects'=>['sub_remove']])->assertOk()->assertJsonPath('data.added',1);
        $this->postJson($dnc.'/removals',$body)->assertConflict();
        $this->postJson($base.'/compliance/eligibility',$contact)->assertOk()->assertJsonPath('data.reason','suppressed');

        $blacklist = $base.'/compliance/blacklist';
        $this->postJson($blacklist.'/import',['subjects'=>['sub_blacklist'],'reason'=>'Test block','source'=>'operator'])->assertOk();
        $blocked = $this->getJson($base.'/configuration/blacklist')->assertOk()->assertJsonPath('data.0.added_by',$owner->id)->json('data.0');
        $this->postJson($blacklist.'/removals',['entries'=>[['id'=>$blocked['id'],'subject'=>'sub_blacklist','recorded_at'=>$blocked['recorded_at']]],
            'reason'=>'Undo test block'])->assertOk()->assertJsonPath('data.removed',1);
        $this->getJson($base.'/configuration/blacklist')->assertOk()->assertJsonPath('meta.total',0);
    }
    public function test_evidence_revocation_and_suppression_precedence(): void
    {
        [$user, $org] = $this->member();
        $this->asMember($user);
        $uri = '/api/v1/organizations/'.$org->id.'/compliance';
        $contact = ['subject_ref' => 'sub_local_case', 'scope' => 'outbound'];
        $this->postJson($uri.'/eligibility', $contact)->assertOk()->assertJsonPath('data.reason', 'missing_evidence');
        $record = [...$contact, 'evidence_ref' => 'ev_local_case', 'source' => 'lab',
            'expires_at' => now()->addDay()->toISOString(), 'retention_review_at' => now()->addMonth()->toISOString()];
        $id = $this->postJson($uri.'/consents', $record)->assertCreated()->json('data.id');
        $this->getJson($uri.'/consents')->assertOk()->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.evidence_ref', 'ev_local_case')->assertJsonPath('data.0.revoked_at', null);
        $this->postJson($uri.'/eligibility', $contact)->assertOk()->assertJsonPath('data.eligible', false)->assertJsonPath('data.reason', 'policy_unavailable');
        $this->postJson($uri.'/consents/'.$id.'/revoke')->assertOk();
        $this->postJson($uri.'/eligibility', $contact)->assertOk()->assertJsonPath('data.reason', 'revoked');
        $this->postJson($uri.'/suppressions/import', ['subjects' => ['sub_local_case','sub_local_case']])->assertOk()->assertJsonPath('data.added', 1)->assertJsonPath('data.duplicates', 1);
        $this->postJson($uri.'/suppressions/import', ['subjects' => ['sub_local_case']])->assertOk()->assertJsonPath('data.added', 0);
        $this->postJson($uri.'/eligibility', $contact)->assertOk()->assertJsonPath('data.reason', 'suppressed');
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'compliance.consent.revoked', 'actor_id' => $user->id, 'scope' => 'organization:'.$org->id]);
        self::assertSame(1, DB::table('contact_suppressions')->where('organization_id', $org->id)->count());
    }

    public function test_scoping_validation_expiry_and_retention_review(): void
    {
        [$owner, $org] = $this->member();
        [$outsider, $other] = $this->member();
        $this->asMember($owner);
        $uri = '/api/v1/organizations/'.$org->id.'/compliance';
        $this->postJson($uri.'/suppressions/import', ['subjects' => ['sub_valid','invalid phone']])->assertUnprocessable();
        $this->getJson($uri.'/suppressions')->assertJsonPath('meta.total', 0);
        $this->getJson($uri.'/consents?unknown=1')->assertUnprocessable();
        $record = new Consent(['subject_ref' => 'sub_expired', 'scope' => 'callback', 'source' => 'lab', 'evidence_ref' => 'ev_expired',
            'granted_at' => now()->subMonth(), 'expires_at' => now()->subDay(), 'retention_review_at' => now()->subHour()]);
        $record->organization_id = $org->id;
        $record->save();
        $this->postJson($uri.'/eligibility', ['subject_ref'=>'sub_expired','scope'=>'callback'])->assertJsonPath('data.reason', 'expired');
        $this->getJson($uri.'/retention-review')->assertOk()->assertJsonPath('data.0.id', $record->id);
        $this->asMember($outsider);
        $this->getJson($uri.'/consents')->assertNotFound();
        $this->postJson('/api/v1/organizations/'.$other->id.'/compliance/consents/'.$record->id.'/revoke')->assertNotFound();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $outsider->id, 'role' => 'viewer']);
        $this->asMember($outsider);
        $this->getJson($uri.'/retention-review')->assertForbidden();
        $this->postJson($uri.'/suppressions/import', ['subjects'=>['sub_other']])->assertForbidden();
    }
}
