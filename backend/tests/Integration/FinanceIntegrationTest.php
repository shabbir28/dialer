<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Billing\UsageCost;
use App\Modules\Identity\User;
use App\Modules\Integrations\ClientToken;
use App\Modules\Integrations\DeliverSyntheticEvent;
use App\Modules\Integrations\EventReceiver;
use App\Modules\Integrations\Subscription;
use App\Modules\Integrations\SyntheticReceiver;
use App\Modules\Organizations\Organization;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class FinanceIntegrationTest extends TestCase
{
    use DatabaseTransactions;
    private Organization $org;
    private User $admin;
    private int $call;
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org=Organization::create(['name'=>(string)Str::uuid()]);
        $this->admin=$this->member('admin');
        $this->signIn($this->admin);
        $this->base='/api/v1/organizations/'.$this->org->id;
        $this->call=DB::table('call_records')->insertGetId(['organization_id'=>$this->org->id,'correlation_id'=>(string)Str::uuid(),
            'started_at'=>'2026-12-01T09:00:00Z','ended_at'=>'2026-12-01T09:01:00Z','last_event_at'=>'2026-12-01T09:01:00Z',
            'state'=>'completed','leg_count'=>1,'has_gaps'=>false]);
        DB::table('call_legs')->insert(['call_id'=>$this->call,'leg_ref'=>'lab','state'=>'completed']);
    }

    private function member(string $role): User
    {
        $user=User::create(['name'=>'Synthetic member','email'=>Str::uuid().'@example.test','password'=>Str::random(40),'platform_role'=>$role])->refresh();
        $this->org->members()->attach($user,['role'=>'owner']);
        return $user;
    }

    private function signIn(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($user,'web')->withSession(['identity.version'=>$user->session_version,'identity.expires_at'=>now()->addHour()->timestamp]);
    }

    public function test_reference_keys_enforce_each_selected_operation_and_keep_the_same_secret_on_edit(): void
    {
        $clients = $this->base.'/integrations/clients';
        $api = '/api/v1/call-control';
        $this->postJson($clients, ['name'=>'Rejected', 'expires_days'=>7, 'permissions'=>['calls:control']])->assertUnprocessable();
        $key = $this->postJson($clients, ['name'=>'Scoped lab', 'expires_days'=>7, 'permissions'=>['cdr:read']])->assertCreated();
        $id = $key->json('data.id');
        $secret = $key->json('data.secret');
        self::assertTrue(str_starts_with($secret, $key->json('data.prefix').'_'));
        self::assertSame(hash('sha256', $secret), ClientToken::findOrFail($id)->token);
        $this->getJson($clients)->assertOk()->assertJsonMissingPath('data.0.token')->assertJsonMissingPath('data.0.secret');
        $other = Organization::create(['name'=>(string) Str::uuid()]);
        $other->members()->attach($this->admin, ['role'=>'owner']);
        $this->patchJson('/api/v1/organizations/'.$other->id.'/integrations/clients/'.$id, ['permissions'=>['calls:read']])->assertNotFound();
        $this->signIn($this->member('auditor'));
        $this->patchJson($clients.'/'.$id,['permissions'=>['calls:read']])->assertForbidden();
        $external = function () use ($secret): void {
            $this->app['auth']->guard('web')->logout();
            $this->app['auth']->forgetGuards();
            $this->flushHeaders();
            $this->withHeader('X-API-Key', $secret);
        };
        $external();
        $this->getJson($api.'/cdr/'.$this->call)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson($api.'/calls')->assertForbidden();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->withToken($secret)->getJson($api.'/cdr?per_page=1')->assertOk()->assertJsonPath('meta.total',1);
        $this->app['auth']->forgetGuards();
        $this->withHeader('X-API-Key','conflict')->getJson($api.'/cdr')->assertUnauthorized();
        $this->flushHeaders();
        $this->signIn($this->admin);
        $this->patchJson($clients.'/'.$id,['permissions'=>ClientToken::operationScopes()])->assertOk()->assertJsonMissingPath('data.secret');
        $external();
        foreach (['calls','cdr','queues','ivr','extensions','campaigns','lists','conferences','users','user-groups'] as $path) {
            $this->app['auth']->forgetGuards();
            $this->getJson($api.'/'.$path.'?per_page=1')->assertOk()->assertJsonPath('meta.per_page',1);
        }
        $this->getJson($api.'/calls/'.$this->call)->assertNotFound();
        $list = $this->postJson($api.'/lists',['name'=>'Lab queue','fields'=>['city']])->assertCreated()->json('data.id');
        $this->patchJson($api.'/lists/'.$list,['name'=>'Updated'])->assertOk();
        $this->getJson($api.'/lists/'.$list.'/leads')->assertOk();
        $leadBody = ['subject_ref'=>'sub_keytest', 'provenance'=>'lab', 'attributes'=>['city'=>'Test']];
        $fromList = $api.'/lists/'.$list.'/leads';
        $lead = $this->postJson($fromList,$leadBody)->assertCreated()->json('data.id');
        $this->patchJson($fromList.'/'.$lead,['attributes'=>['city'=>'Changed']])->assertOk();
        $this->deleteJson($fromList.'/'.$lead)->assertOk();
        $leadBody['subject_ref'] = 'sub_keytwo';
        $lead = $this->postJson($api.'/leads',$leadBody+['list_id'=>$list])->assertCreated()->json('data.id');
        $this->getJson($api.'/leads')->assertOk()->assertJsonPath('meta.total',1);
        $this->getJson($api.'/leads/'.$lead)->assertOk();
        $this->patchJson($api.'/leads/'.$lead,['attributes'=>['city'=>'Reviewed']])->assertOk();
        $this->deleteJson($api.'/leads/'.$lead)->assertOk();
        foreach (['extensions'=>'endpoint','campaigns'=>'service'] as $resource=>$kind) {
            $url = $api.'/'.$resource;
            $row = $this->postJson($url,['name'=>'Lab record','code'=>'LAB','kind'=>$kind])->assertCreated()->json('data.id');
            $this->patchJson($url.'/'.$row,['name'=>'Second label'])->assertOk();
            $this->deleteJson($url.'/'.$row)->assertOk();
        }
        $this->postJson($api.'/extensions',['name'=>'Wrong type','code'=>'LAB','kind'=>'carrier'])->assertUnprocessable();
        $conference = ['name'=>'Synthetic room','fields'=>['extension'=>'labext','seats'=>4]];
        $room = $this->postJson($api.'/conferences',$conference)->assertCreated()->json('data.id');
        $this->patchJson($api.'/conferences/'.$room,$conference+['expected_version'=>1])->assertOk();
        $this->deleteJson($api.'/conferences/'.$room,['expected_version'=>2])->assertOk();
        $branch=DB::table('organization_branches')->insertGetId(['organization_id'=>$this->org->id,'name'=>'Test branch']);
        $team=$this->postJson($api.'/user-groups',['name'=>'Group','branch_id'=>$branch])->assertCreated()->json('data.id');
        $this->patchJson($api.'/user-groups/'.$team,['name'=>'Renamed'])->assertOk();
        $this->deleteJson($api.'/user-groups/'.$team)->assertOk();
        $queue=$this->postJson($api.'/queues',['name'=>'Service','code'=>'queue','kind'=>'queue'])->assertCreated()->json('data.id');
        $this->getJson($api.'/queues/'.$queue.'/settings')->assertOk();
        $this->putJson($api.'/queues/'.$queue.'/settings',['expected_version'=>0,'settings'=>['press_one'=>true]])->assertOk();
        $this->postJson($api.'/queues',['name'=>'Wrong type','code'=>'did','kind'=>'did'])->assertUnprocessable();
        $did = DB::table('inbound_destinations')->insertGetId(['organization_id'=>$this->org->id,'name'=>'Lab DID','code'=>'labdid','kind'=>'did','status'=>'approved']);
        $flow = ['name'=>'Lab IVR','did_id'=>$did,'graph'=>['entry'=>'stop','nodes'=>[['key'=>'stop','type'=>'stop']]]];
        $this->getJson($api.'/queues/'.$did.'/settings')->assertNotFound();
        $menu = $this->postJson($api.'/ivr',$flow)->assertCreated()->json('data.id');
        $this->patchJson($api.'/ivr/'.$menu,$flow+['expected_version'=>1])->assertOk();
        $active = DB::table('call_records')->insertGetId(['organization_id'=>$this->org->id,'correlation_id'=>'synthetic-active',
            'state'=>'active','leg_count'=>1,'last_event_at'=>now()]);
        DB::table('call_legs')->insert(['call_id'=>$active,'leg_ref'=>'lab','state'=>'active']);
        $this->getJson($api.'/calls/'.$active)->assertOk();
        $this->getJson($api.'/lists?organization_id='.$other->id)->assertUnprocessable();
        $foreign = \App\Modules\Leads\LeadList::forceCreate(['name'=>'Foreign', 'fields'=>[], 'organization_id'=>$other->id]);
        $this->patchJson($api.'/lists/'.$foreign->id,['name'=>'Not allowed'])->assertNotFound();
        $this->deleteJson($api.'/lists/'.$list)->assertOk();
        $this->signIn($this->admin);
        $this->patchJson($clients.'/'.$id,['permissions'=>['calls:read']])->assertOk();
        $external();
        $this->getJson($api.'/cdr')->assertForbidden();
        $this->getJson($api.'/calls')->assertOk();
        $this->signIn($this->admin);
        $this->deleteJson($clients.'/'.$id)->assertOk();
        $external();
        $this->getJson($api.'/calls')->assertUnauthorized();
    }

    public function test_immutable_rates_rounding_discrepancies_and_finance_role(): void
    {
        $carrier=DB::table('carrier_assets')->insertGetId(['organization_id'=>$this->org->id,'code'=>'US','kind'=>'carrier','name'=>'Synthetic US']);
        $rates=$this->base.'/billing/rates';
        $entries=$this->base.'/billing/reconciliations';
        $rate=['carrier_id'=>$carrier,'currency'=>'USD','micros_per_minute'=>15000,'effective_at'=>'2026-11-01T00:00:00Z'];
        $rateId=$this->postJson($rates,$rate)->assertCreated()->json('data.id');
        $this->postJson($rates,$rate)->assertConflict();
        $this->getJson($rates)->assertOk()->assertJsonPath('data.0.id',$rateId)->assertJsonPath('data.0.currency','USD');
        $usage=['carrier_id'=>$carrier,'call_id'=>$this->call,'currency'=>'USD','reference'=>'test-1','reported_seconds'=>60,'reported_minor'=>1];
        $saved=$this->postJson($entries,$usage)->assertOk()->assertJsonPath('data.status','discrepancy')->assertJsonPath('data.rate_id',$rateId)
            ->assertJsonPath('data.expected_minor',2)->assertJsonPath('data.difference_minor',-1)->json('data.id');
        $this->getJson($entries)->assertOk()->assertJsonPath('data.0.id',$saved)
            ->assertJsonPath('data.0.rate_id',$rateId)->assertJsonPath('data.0.expected_minor',2);
        $this->postJson($rates,[...$rate,'effective_at'=>'2026-11-20T00:00:00Z','micros_per_minute'=>90000])->assertCreated();
        $this->postJson($entries,$usage)->assertOk()->assertJsonPath('data.id',$saved)->assertJsonPath('data.expected_minor',2);
        $this->postJson($entries,[...$usage,'reported_minor'=>2])->assertConflict();
        $this->postJson($entries,[...$usage,'reference'=>'test-2','currency'=>'JPY'])->assertOk()->assertJsonPath('data.status','rate_missing');
        self::assertSame(0,UsageCost::minor(60,4999,'USD'));
        self::assertSame(1,UsageCost::minor(60,5000,'USD'));
        self::assertSame(1,UsageCost::minor(60,500000,'JPY'));
        $other=Organization::create(['name'=>(string)Str::uuid()]);
        $this->getJson('/api/v1/organizations/'.$other->id.'/billing/summary')->assertNotFound();
        $this->getJson('/api/v1/organizations/'.$other->id.'/billing/rates')->assertNotFound();
        $this->signIn($this->member('auditor'));
        $this->getJson($this->base.'/billing/summary')->assertOk()->assertJsonCount(2,'data.currencies');
        $this->postJson($rates,$rate)->assertForbidden();
        $this->signIn($this->member('operator'));
        $this->getJson($entries)->assertForbidden();
    }

    public function test_expiring_org_bound_bearer_and_private_field_maps(): void
    {
        $base=$this->base.'/integrations';
        $issued=$this->postJson($base.'/clients',['name'=>'Synthetic CRM','expires_days'=>1])->assertCreated();
        $id=$issued->json('data.id');
        $secret=$issued->json('data.secret');
        $this->getJson($base.'/clients')->assertOk()->assertJsonMissingPath('data.0.secret')->assertJsonMissingPath('data.0.token');
        self::assertFalse(str_contains(ClientToken::findOrFail($id)->token,explode('|',$secret,2)[1]));
        $mapping=$this->postJson($base.'/mappings',['name'=>'Review','direction'=>'import','fields'=>['lead_status'=>'status']])->assertCreated()->json('data.id');
        $this->postJson($base.'/mappings/'.$mapping.'/preview',['record'=>['status'=>'new']])->assertOk()->assertJsonPath('data.record.lead_status','new');
        $this->postJson($base.'/mappings/'.$mapping.'/preview',['record'=>['status'=>'new','email'=>'synthetic']])->assertUnprocessable();
        $this->postJson($base.'/mappings',['name'=>'Private','direction'=>'export','fields'=>['phone'=>'status']])->assertUnprocessable();
        $other = Organization::create(['name'=>(string) Str::uuid()]);
        $other->members()->attach($this->admin, ['role'=>'owner']);
        $this->getJson($base.'/mappings')->assertOk()->assertJsonPath('data.0.id',$mapping)
            ->assertJsonPath('data.0.fields.lead_status','status');
        $this->getJson('/api/v1/organizations/'.$other->id.'/integrations/mappings')->assertOk()->assertJsonPath('meta.total',0);
        $this->postJson('/api/v1/organizations/'.$other->id.'/integrations/mappings/'.$mapping.'/preview',
            ['record'=>['status'=>'new']])->assertNotFound();
        $this->signIn($this->member('auditor'));
        $this->postJson($base.'/mappings/'.$mapping.'/preview',['record'=>['status'=>'open']])->assertOk();
        $this->postJson($base.'/clients',['name'=>'No privilege','expires_days'=>1])->assertForbidden();

        // A new request with no session cookie must authenticate solely via the token.
        $external='/api/v1/integration-data/organizations/'.$this->org->id.'/summary';
        $this->app['auth']->guard('web')->logout();
        $this->app['auth']->forgetGuards();
        $this->withToken('invalid-id|synthetic')->getJson($external)->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($secret)->getJson($external)->assertOk()->assertJsonPath('data.call_count',1);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/integration-data/organizations/'.($this->org->id+1000).'/summary')->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
        $token=ClientToken::findOrFail($id);
        $token->forceFill(['abilities'=>['organizations.read']])->save();
        $this->app['auth']->forgetGuards();
        $this->getJson($external)->assertForbidden();
        $token->forceFill(['expires_at'=>now()->subMinute()])->save();
        $this->app['auth']->forgetGuards();
        $this->getJson($external)->assertUnauthorized();
        $this->signIn($this->admin);
        $this->deleteJson($base.'/clients/'.$id)->assertOk()->assertJsonPath('data.revoked',true);
        $this->app['auth']->guard('web')->logout();
        $this->app['auth']->forgetGuards();
        $this->getJson($external)->assertUnauthorized();
    }

    public function test_synthetic_signatures_deduplication_bounded_retries_and_redaction(): void
    {
        Queue::fake();
        $base=$this->base.'/integrations';
        $sub=$this->postJson($base.'/subscriptions',['name'=>'Synthetic sink'])->assertCreated()->assertJsonMissingPath('data.signing_key')->json('data.id');
        $this->postJson($base.'/subscriptions',['name'=>'No external transport','url'=>'https://invalid.test'])->assertUnprocessable();
        $this->getJson($base.'/subscriptions')->assertOk()->assertJsonPath('data.0.id',$sub)
            ->assertJsonMissingPath('data.0.signing_key');
        $url=$base.'/subscriptions/'.$sub.'/deliveries';
        $first=$this->postJson($url,['call_id'=>$this->call])->assertStatus(202)->json('data');
        $this->postJson($url,['call_id'=>$this->call])->assertStatus(202)->assertJsonPath('data.id',$first['id']);
        $job=new DeliverSyntheticEvent($first['id'],$this->admin->id);
        $sink=new SyntheticReceiver();
        $job->handle($sink);
        $job->handle($sink);
        self::assertSame(1,DB::table('integration_receipts')->where('event_id',$first['event_id'])->count());
        $this->getJson($base.'/deliveries')->assertOk()->assertJsonPath('data.0.state','delivered')->assertJsonPath('data.0.attempts',1);
        $subscription=Subscription::findOrFail($sub);
        self::assertNotSame($subscription->signing_key,$subscription->getRawOriginal('signing_key'));
        foreach (['stale','bad-signature'] as $case) {
            $time=now()->timestamp-($case==='stale'?400:0);
            $body=json_encode(['event'=>'call.completed','event_id'=>$first['event_id'],'resource_id'=>$this->call,'source'=>'synthetic'], JSON_THROW_ON_ERROR);
            $sig=hash_hmac('sha256',$time.'.'.$first['event_id'].'.'.$body,$case==='stale'?$subscription->signing_key:'synthetic-wrong-key');
            try { $sink->accept($subscription,$first['event_id'],$time,$body,$sig); self::fail('Receiver accepted invalid input.'); }
            catch (RuntimeException $e) {self::assertSame('Synthetic signature rejected.',$e->getMessage());}
        }
        $other=$this->postJson($base.'/subscriptions',['name'=>'Fault exercise'])->assertCreated()->json('data.id');
        $id=$this->postJson($base.'/subscriptions/'.$other.'/deliveries',['call_id'=>$this->call])->assertStatus(202)->json('data.id');
        $failing=new class implements EventReceiver {
            public function accept(Subscription $subscription,string $eventId,int $timestamp,string $body,string $signature):void {throw new RuntimeException('synthetic-private');}
        };
        $retry=new DeliverSyntheticEvent($id,$this->admin->id);
        for($attempt=1;$attempt<=3;$attempt++){
            try{$retry->handle($failing);self::fail('Expected failure.');}catch(RuntimeException $e){self::assertSame('The local synthetic receiver could not accept the event.',$e->getMessage());}
        }
        $retry->handle($failing);
        self::assertSame('failed',DB::table('integration_deliveries')->where('id',$id)->value('state'));
        self::assertSame(3,DB::table('integration_deliveries')->where('id',$id)->value('attempts'));
        $last=$this->postJson($base.'/subscriptions',['name'=>'Removed member'])->assertCreated()->json('data.id');
        $pending=$this->postJson($base.'/subscriptions/'.$last.'/deliveries',['call_id'=>$this->call])->assertStatus(202)->json('data');
        $this->org->members()->detach($this->admin);
        $this->getJson($base.'/subscriptions')->assertNotFound();
        (new DeliverSyntheticEvent($pending['id'],$this->admin->id))->handle($sink);
        self::assertSame('rejected',DB::table('integration_deliveries')->where('id',$pending['id'])->value('state'));
        self::assertFalse(DB::table('integration_receipts')->where('event_id',$pending['event_id'])->exists());
    }
}
