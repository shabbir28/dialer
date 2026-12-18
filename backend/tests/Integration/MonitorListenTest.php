<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Workspace\ConfigurationRecord;
use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MonitorListenTest extends WorkspaceTestCase
{
    private function person($org, string $platformRole, string $number, bool $line = true): User
    {
        $user = User::create(['name' => ucfirst($platformRole).' '.$number, 'email' => Str::uuid().'@example.test', 'password' => Str::random(40), 'platform_role' => $platformRole])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => 'viewer']);
        if ($line) {
            DB::table('carrier_assets')->insert(['organization_id' => $org->id, 'code' => 'EP'.$number, 'kind' => 'endpoint', 'name' => 'Line '.$number]);
            ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'extension-profiles', 'name' => 'Line '.$number, 'version' => 1,
                'fields' => ['assigned_user_id' => $user->id, 'softphone' => 'Yes', 'status' => 'Active', 'number' => $number, 'asset_code' => 'EP'.$number]]);
        }

        return $user;
    }

    private function onCall(int $org, string $number): void
    {
        $call = DB::table('call_records')->insertGetId(['organization_id' => $org, 'correlation_id' => 'listen-'.$number, 'state' => 'active', 'direction' => 'outbound',
            'started_at' => now()->subSeconds(30), 'last_event_at' => now(), 'leg_count' => 1, 'has_gaps' => false]);
        DB::table('call_legs')->insert(['call_id' => $call, 'leg_ref' => 'PJSIP/'.$number.'-0000abcd', 'state' => 'active', 'started_at' => now()->subSeconds(30), 'answered_at' => now()->subSeconds(20)]);
    }

    private function url(int $org): string
    {
        return '/api/v1/organizations/'.$org.'/monitoring/listen';
    }

    public function test_a_team_lead_listens_to_an_agent_on_their_campaign_and_it_is_audited(): void
    {
        [$owner, $org] = $this->member();
        $lead = $this->person($org, 'team_lead', '2001');
        $agent = $this->person($org, 'agent', '2002');
        $this->asMember($owner);
        $campaign = $this->postJson('/api/v1/organizations/'.$org->id.'/campaigns', ['code' => 'LS', 'name' => 'Listen', 'kind' => 'outreach', 'options' => ['dial_mode' => 'Manual']])->assertCreated()->json('data.id');
        DB::table('campaign_assignments')->insert([['organization_id' => $org->id, 'user_id' => $lead->id, 'campaign_id' => $campaign, 'created_at' => now()],
            ['organization_id' => $org->id, 'user_id' => $agent->id, 'campaign_id' => $campaign, 'created_at' => now()]]);
        $this->onCall($org->id, '2002');

        $this->asMember($lead);
        $this->postJson($this->url($org->id), ['agent_id' => $agent->id])->assertOk()
            ->assertJsonPath('data.agent', $agent->name)->assertJsonPath('data.dispatched', false);   // the test provider only simulates
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'monitoring.listen', 'resource_id' => (string) $agent->id]);
    }

    public function test_listening_is_refused_for_an_agent_outside_the_campaigns_and_for_people_without_the_permission(): void
    {
        [$owner, $org] = $this->member();
        $lead = $this->person($org, 'team_lead', '2011');
        $other = $this->person($org, 'agent', '2012');
        $peer = $this->person($org, 'agent', '2013');
        $this->onCall($org->id, '2012');
        $this->asMember($lead);
        $this->postJson($this->url($org->id), ['agent_id' => $other->id])->assertForbidden();   // no shared campaign
        $this->asMember($peer);
        $this->postJson($this->url($org->id), ['agent_id' => $other->id])->assertForbidden();   // an agent cannot listen
    }

    public function test_it_needs_the_agent_to_be_on_a_call_and_the_supervisor_to_have_an_extension(): void
    {
        [$owner, $org] = $this->member();
        $agent = $this->person($org, 'agent', '2022');
        $this->asMember($owner);
        $this->postJson($this->url($org->id), ['agent_id' => $agent->id])->assertUnprocessable();   // the owner has no extension of their own
        $supervisor = $this->person($org, 'admin', '2021');
        $this->asMember($supervisor);
        $this->postJson($this->url($org->id), ['agent_id' => $agent->id])->assertStatus(409);       // the agent is not on a call
        $this->postJson($this->url($org->id), ['agent_id' => $supervisor->id])->assertUnprocessable();   // not your own call
    }
}
