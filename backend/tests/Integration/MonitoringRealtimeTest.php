<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MonitoringRealtimeTest extends WorkspaceTestCase
{
    public function test_main_report_counts_calls_agents_and_respects_filters_and_campaign_access(): void
    {
        [$super, $org] = $this->member();
        [, $other] = $this->member();
        $this->asMember($super);
        $path = '/api/v1/organizations/'.$org->id.'/monitoring/realtime';
        $campaigns = '/api/v1/organizations/'.$org->id.'/campaigns';
        $fe = $this->postJson($campaigns, ['code' => 'FE', 'name' => 'FE', 'kind' => 'outreach',
            'options' => ['dial_mode' => 'Ratio', 'requested_status' => 'Active', 'dial_level' => 20, 'manual_ring' => 37, 'abandon_wait' => 30]])->assertCreated()->json('data.id');
        $med = $this->postJson($campaigns, ['code' => 'MED', 'name' => 'Medicare', 'kind' => 'outreach',
            'options' => ['dial_mode' => 'Manual', 'requested_status' => 'Draft', 'dial_level' => 1.5]])->assertCreated()->json('data.id');
        $branch = DB::table('organization_branches')->insertGetId(['organization_id' => $org->id, 'name' => 'Main']);
        $closers = DB::table('organization_teams')->insertGetId(['organization_id' => $org->id, 'branch_id' => $branch, 'name' => 'Closers']);

        $agent = function (string $name, ?int $team, bool $paused, int $campaign, int $idle = 5) use ($org): int {
            $user = User::create(['email' => Str::uuid().'@example.test', 'name' => $name, 'password' => Str::random(36), 'platform_role' => 'agent'])->refresh();
            DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => 'viewer',
                'team_id' => $team, 'agent_paused' => $paused, 'agent_status_at' => now()->subSeconds(75)]);
            DB::table('campaign_assignments')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'campaign_id' => $campaign, 'created_at' => now()]);
            DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->subSeconds($idle)->timestamp]);
            return $user->id;
        };
        $ready = $agent('Ready agent', $closers, false, $fe);
        $agent('Paused agent', null, true, $fe);
        $agent('Medicare agent', null, false, $med);
        $agent('Gone agent', null, false, $fe, 3600); // no recent session: not logged in
        DB::table('softphone_calls')->insert(['organization_id' => $org->id, 'user_id' => $ready, 'client_ref' => (string) Str::uuid(), 'direction' => 'outbound',
            'number' => '1001', 'outcome' => 'completed', 'duration_seconds' => 30, 'started_at' => now(), 'created_at' => now()->subHour()]);

        foreach ([['ring', 'outbound', null, 0], ['wait', 'inbound', 'support', 0], ['talk', 'outbound', null, 60]] as [$name, $direction, $queue, $talking]) {
            $id = DB::table('call_records')->insertGetId(['organization_id' => $org->id, 'correlation_id' => $name, 'state' => 'active', 'direction' => $direction,
                'queue_code' => $queue, 'started_at' => now()->subSeconds(70), 'last_event_at' => now()->subSeconds(5), 'leg_count' => 1, 'has_gaps' => false]);
            DB::table('call_legs')->insert(['call_id' => $id, 'leg_ref' => 'a', 'state' => 'active', 'started_at' => now()->subSeconds(70),
                'answered_at' => $talking ? now()->subSeconds($talking) : null]);
        }
        $lost = DB::table('call_records')->insertGetId(['organization_id' => $org->id, 'correlation_id' => 'lost', 'state' => 'completed', 'direction' => 'outbound',
            'started_at' => now()->subMinutes(3), 'ended_at' => now()->subMinutes(2), 'last_event_at' => now()->subMinutes(2), 'leg_count' => 1, 'has_gaps' => false]);
        DB::table('call_legs')->insert(['call_id' => $lost, 'leg_ref' => 'a', 'state' => 'completed', 'started_at' => now()->subMinutes(3), 'ended_at' => now()->subMinutes(2)]);
        DB::table('call_records')->insert(['organization_id' => $other->id, 'correlation_id' => 'foreign', 'state' => 'active', 'direction' => 'outbound',
            'started_at' => now(), 'last_event_at' => now(), 'leg_count' => 0, 'has_gaps' => false]);

        $report = $this->getJson($path)->assertOk()
            ->assertJsonPath('data.scope.label', 'ALL-ACTIVE CAMPAIGNS')->assertJsonPath('data.settings.dialer', 'OFF')
            ->assertJsonPath('data.today.calls', 4)->assertJsonPath('data.today.answered', 1)->assertJsonPath('data.today.dropped', 1)
            ->assertJsonPath('data.today.drop_percent', 25)
            ->assertJsonPath('data.live.active_calls', 3)->assertJsonPath('data.live.ringing', 1)->assertJsonPath('data.live.waiting', 1)
            ->assertJsonPath('data.live.agents_logged_in', 3)->assertJsonPath('data.live.agents_waiting', 2)->assertJsonPath('data.live.agents_paused', 1)
            ->assertJsonCount(2, 'data.teams.0') // id and name
            ->json('data');
        $this->assertSame(1, $report['settings']['dial_level']); // the Dialer Settings level (default 1) replaces the old per-campaign figures
        $this->assertSame('MIXED', $report['settings']['dial_method']);
        $row = collect($report['agents'])->firstWhere('user', 'Ready agent');
        $this->assertSame(['READY', 'Closers', 'FE', 1], [$row['status'], $row['team'], $row['campaign'], $row['calls']]);
        $this->assertGreaterThanOrEqual(75, $row['seconds']);

        $one = $this->getJson($path.'?campaign_id='.$fe)->assertOk()->assertJsonPath('data.scope.label', 'FE')
            ->assertJsonPath('data.settings.dial_level', 1)->assertJsonPath('data.settings.dial_method', 'RATIO')->assertJsonPath('data.settings.auto_dial', true)
            ->assertJsonPath('data.settings.ring_seconds', 37)->assertJsonPath('data.settings.max_wait_seconds', 30)
            ->assertJsonPath('data.live.agents_logged_in', 2)->json('data');
        $this->assertNotContains('Medicare agent', array_column($one['agents'], 'user'));
        $this->getJson($path.'?hide_paused=1')->assertOk()->assertJsonPath('data.live.agents_logged_in', 2)->assertJsonPath('data.live.agents_paused', 0);
        $this->getJson($path.'?team_id='.$closers)->assertOk()->assertJsonPath('data.live.agents_logged_in', 1)->assertJsonPath('data.scope.team', 'Closers');
        $this->getJson($path.'?campaign_id=999999999')->assertNotFound();
        $this->getJson($path.'?campaign_id=abc')->assertUnprocessable();
        $this->getJson('/api/v1/organizations/'.$other->id.'/monitoring/realtime')->assertNotFound();

        // An Admin only sees the campaigns assigned to them.
        $admin = User::create(['email' => Str::uuid().'@example.test', 'name' => 'FE admin', 'password' => Str::random(36), 'platform_role' => 'operator'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $admin->id, 'role' => 'manager']);
        DB::table('campaign_assignments')->insert(['organization_id' => $org->id, 'user_id' => $admin->id, 'campaign_id' => $fe, 'created_at' => now()]);
        $this->asMember($admin);
        $seen = $this->getJson($path)->assertOk()->assertJsonPath('data.settings.dial_level', 1)->json('data');
        $this->assertSame(['FE'], array_column($seen['campaigns'], 'name'));
        $this->assertNotContains('Medicare agent', array_column($seen['agents'], 'user'));
        $this->getJson($path.'?campaign_id='.$med)->assertNotFound();
    }

    public function test_numbers_the_auto_dialer_is_ringing_show_live_until_the_customer_answers_or_the_ring_time_is_over(): void
    {
        [$super, $org] = $this->member();
        [, $other] = $this->member();
        $this->asMember($super);
        $path = '/api/v1/organizations/'.$org->id.'/monitoring/realtime';
        $fe = $this->postJson('/api/v1/organizations/'.$org->id.'/campaigns', ['code' => 'FE', 'name' => 'FE', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $med = $this->postJson('/api/v1/organizations/'.$org->id.'/campaigns', ['code' => 'MED', 'name' => 'Medicare', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $attempt = fn (int $organization, int $campaign, string $number, string $outcome, int $ago) => DB::table('auto_dial_attempts')->insertGetId(['organization_id' => $organization,
            'campaign_id' => $campaign, 'number' => $number, 'outcome' => $outcome, 'created_at' => now()->subSeconds($ago)]);
        $ringing = $attempt($org->id, $fe, '12145550111', 'placed', 12);
        $attempt($org->id, $fe, '12145550112', 'answered', 5);   // the customer picked up: a waiting call now, not ringing
        $attempt($org->id, $fe, '12145550113', 'placed', 200);   // rang out long ago
        $attempt($org->id, $fe, '12145550114', 'refused', 3);
        $attempt($org->id, $med, '12145550115', 'placed', 20);
        $foreign = DB::table('campaigns')->insertGetId(['organization_id' => $other->id, 'code' => 'X', 'name' => 'Other', 'kind' => 'outreach', 'provider_key' => 'other-'.Str::random(5), 'current_version' => 0]);
        $attempt($other->id, $foreign, '12145550116', 'placed', 4);

        $all = $this->getJson($path)->assertOk()->assertJsonPath('data.live.ringing', 2)->assertJsonPath('data.live.active_calls', 2)->assertJsonCount(2, 'data.ringing_calls');
        $first = $all->json('data.ringing_calls.0');
        self::assertSame($ringing, $first['id']);
        self::assertSame('FE', $first['campaign']);
        self::assertSame('••••0111', $first['number'], 'the number is masked');
        self::assertGreaterThanOrEqual(12, $first['seconds']);
        self::assertStringNotContainsString('2145550111', json_encode($all->json('data')));
        // One campaign only, and nothing from another workspace.
        $this->getJson($path.'?campaign_id='.$fe)->assertOk()->assertJsonPath('data.live.ringing', 1)->assertJsonPath('data.ringing_calls.0.campaign', 'FE');

        // The dialler reads ON once the auto dialer works through a list attached to the campaign.
        config(['dialer.auto_dial.enabled' => true]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.settings.dialer', 'OFF');
        $list = DB::table('lead_lists')->insertGetId(['organization_id' => $org->id, 'name' => 'Upload', 'fields' => '[]']);
        DB::table('configuration_records')->insert(['organization_id' => $org->id, 'kind' => 'list-preferences', 'name' => (string) $list, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            'fields' => json_encode(['campaign_id' => $fe])]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.settings.dialer', 'ON')->assertJsonPath('data.settings.auto_dial', true);
        $this->getJson($path.'?campaign_id='.$med)->assertOk()->assertJsonPath('data.settings.dialer', 'OFF');
    }

    public function test_softphone_call_phase_shows_the_agent_in_a_call_until_the_heartbeat_stops(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $path = '/api/v1/organizations/'.$org->id.'/monitoring/realtime';
        $fe = $this->postJson('/api/v1/organizations/'.$org->id.'/campaigns', ['code' => 'FE', 'name' => 'FE', 'kind' => 'outreach',
            'options' => ['dial_mode' => 'Manual', 'requested_status' => 'Active']])->assertCreated()->json('data.id');
        $agent = User::create(['email' => Str::uuid().'@example.test', 'name' => 'Caller', 'password' => Str::random(36), 'platform_role' => 'agent'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $agent->id, 'role' => 'viewer', 'agent_paused' => false]);
        DB::table('campaign_assignments')->insert(['organization_id' => $org->id, 'user_id' => $agent->id, 'campaign_id' => $fe, 'created_at' => now()]);
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $agent->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        $state = '/api/v1/organizations/'.$org->id.'/softphone/call-state';

        $this->asMember($agent);
        $this->putJson($state, ['phase' => 'bogus'])->assertUnprocessable();
        $this->putJson($state, ['phase' => 'connected'])->assertOk()->assertJsonPath('data.phase', 'connected');
        $this->asMember($super);
        $report = $this->getJson($path)->assertOk()->assertJsonPath('data.live.agents_in_calls', 1)->assertJsonPath('data.live.agents_waiting', 0)
            ->assertJsonPath('data.live.active_calls', 1)->assertJsonPath('data.live.ringing', 0)->json('data');
        $this->assertSame('INCALL', $report['agents'][0]['status']);
        $this->assertArrayNotHasKey('phase', $report['agents'][0]);

        $this->asMember($agent);
        $this->putJson($state, ['phase' => 'dialing'])->assertOk();
        $this->asMember($super);
        $this->getJson($path)->assertOk()->assertJsonPath('data.live.ringing', 1)->assertJsonPath('data.live.active_calls', 1)
            ->assertJsonPath('data.agents.0.status', 'RINGING');

        $this->asMember($agent);
        $this->putJson($state, ['phase' => 'wrapup'])->assertOk();
        $this->asMember($super);
        $this->getJson($path)->assertOk()->assertJsonPath('data.agents.0.status', 'DISPO')->assertJsonPath('data.live.active_calls', 0);

        // A browser that stopped sending heartbeats no longer counts as in a call.
        DB::table('organization_memberships')->where('user_id', $agent->id)->update(['agent_call_state' => 'connected', 'agent_call_seen_at' => now()->subSeconds(120)]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.agents.0.status', 'READY')->assertJsonPath('data.live.active_calls', 0);

        // Whatever the disposition was, an agent who becomes free starts a new Ready timer at zero.
        DB::table('organization_memberships')->where('user_id', $agent->id)->update(['agent_status_at' => now()->subHour()]);
        $this->asMember($agent);
        $this->putJson($state, ['phase' => 'connected'])->assertOk();
        $this->putJson($state, ['phase' => 'idle'])->assertOk();
        $this->asMember($super);
        $row = $this->getJson($path)->assertOk()->assertJsonPath('data.agents.0.status', 'READY')->json('data.agents.0');
        $this->assertLessThan(10, $row['seconds']);
    }

    public function test_an_extension_that_the_call_server_is_ringing_shows_the_agent_as_ringing_without_the_browser(): void
    {
        [$super, $org] = $this->member();
        $agent = User::create(['email' => Str::uuid().'@example.test', 'name' => 'Ringer', 'password' => Str::random(36), 'platform_role' => 'agent'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $agent->id, 'role' => 'viewer', 'agent_paused' => false, 'agent_status_at' => now()->subHour()]);
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $agent->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        DB::table('configuration_records')->insert(['organization_id' => $org->id, 'kind' => 'extension-profiles', 'name' => 'Line 1001', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            'fields' => json_encode(['assigned_user_id' => $agent->id, 'number' => '1001', 'status' => 'Active', 'softphone' => 'Yes'])]);
        $this->asMember($super);
        $path = '/api/v1/organizations/'.$org->id.'/monitoring/realtime';
        $this->getJson($path)->assertOk()->assertJsonPath('data.agents.0.status', 'READY');

        $call = DB::table('call_records')->insertGetId(['organization_id' => $org->id, 'correlation_id' => 'r1', 'state' => 'active', 'direction' => 'inbound', 'started_at' => now()->subSeconds(12),
            'last_event_at' => now(), 'leg_count' => 1, 'has_gaps' => false]);
        DB::table('call_legs')->insert(['call_id' => $call, 'leg_ref' => 'PJSIP/1001-0000000a', 'state' => 'active', 'started_at' => now()->subSeconds(12)]);
        $row = $this->getJson($path)->assertOk()->assertJsonPath('data.agents.0.status', 'RINGING')->json('data.agents.0');
        $this->assertLessThan(20, $row['seconds']);

        DB::table('call_legs')->where('call_id', $call)->update(['answered_at' => now()]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.agents.0.status', 'READY');
    }

    public function test_a_call_the_call_server_reports_and_the_agents_softphone_reports_counts_once(): void
    {
        [$super, $org] = $this->member();
        $agent = User::create(['email' => Str::uuid().'@example.test', 'name' => 'Talker', 'password' => Str::random(36), 'platform_role' => 'agent'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $agent->id, 'role' => 'viewer', 'agent_paused' => false]);
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $agent->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        DB::table('configuration_records')->insert(['organization_id' => $org->id, 'kind' => 'extension-profiles', 'name' => 'Line 1004', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            'fields' => json_encode(['assigned_user_id' => $agent->id, 'number' => '1004', 'status' => 'Active', 'softphone' => 'Yes'])]);
        $path = '/api/v1/organizations/'.$org->id.'/monitoring/realtime';

        // The call server rings the agent's extension; the browser has not reported anything yet.
        $call = DB::table('call_records')->insertGetId(['organization_id' => $org->id, 'correlation_id' => 'in1', 'state' => 'active', 'direction' => 'inbound', 'customer_number' => '15550102594',
            'started_at' => now()->subSeconds(5), 'last_event_at' => now(), 'leg_count' => 2, 'has_gaps' => false]);
        DB::table('call_legs')->insert([
            ['call_id' => $call, 'leg_ref' => 'PJSIP/trk-1-2-3-4-000000b4', 'state' => 'active', 'started_at' => now()->subSeconds(5), 'answered_at' => null],
            ['call_id' => $call, 'leg_ref' => 'PJSIP/1004-000000b5', 'state' => 'active', 'started_at' => now()->subSeconds(3), 'answered_at' => null],
        ]);
        $this->asMember($super);
        $this->getJson($path)->assertOk()->assertJsonPath('data.agents.0.status', 'RINGING')
            ->assertJsonPath('data.live.active_calls', 1)->assertJsonPath('data.live.ringing', 1);

        // The agent answers: the call server and the softphone both report the same call.
        DB::table('call_legs')->where('leg_ref', 'PJSIP/1004-000000b5')->update(['answered_at' => now()->subSeconds(30)]);
        $this->asMember($agent);
        $this->putJson('/api/v1/organizations/'.$org->id.'/softphone/call-state', ['phase' => 'connected'])->assertOk();
        $this->asMember($super);
        $row = $this->getJson($path)->assertOk()->assertJsonPath('data.live.active_calls', 1)->assertJsonPath('data.live.ringing', 0)
            ->assertJsonPath('data.live.agents_in_calls', 1)->json('data.agents.0');
        $this->assertSame('••••2594', $row['customer']);
        $this->assertArrayNotHasKey('call_id', $row);

        // A long call the call server has been quiet about still counts once, from the softphone.
        DB::table('call_records')->where('id', $call)->update(['last_event_at' => now()->subMinutes(5)]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.live.active_calls', 1)->assertJsonPath('data.live.ringing', 0);
    }

    public function test_an_agent_in_a_3_way_shows_the_seconds_since_the_person_transferred_to_joined(): void
    {
        [$super, $org] = $this->member();
        $agent = User::create(['email' => Str::uuid().'@example.test', 'name' => 'Warm', 'password' => Str::random(36), 'platform_role' => 'agent'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $agent->id, 'role' => 'viewer', 'agent_paused' => false]);
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $agent->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        DB::table('configuration_records')->insert(['organization_id' => $org->id, 'kind' => 'extension-profiles', 'name' => 'Line 1005', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            'fields' => json_encode(['assigned_user_id' => $agent->id, 'number' => '1005', 'status' => 'Active', 'softphone' => 'Yes'])]);
        $path = '/api/v1/organizations/'.$org->id.'/monitoring/realtime';
        $call = DB::table('call_records')->insertGetId(['organization_id' => $org->id, 'correlation_id' => 'tw1', 'state' => 'active', 'direction' => 'outbound', 'customer_number' => '15550102777',
            'started_at' => now()->subMinute(), 'last_event_at' => now(), 'leg_count' => 2, 'has_gaps' => false]);
        DB::table('call_legs')->insert([
            ['call_id' => $call, 'leg_ref' => 'PJSIP/trk-1-2-3-4-000000c4', 'state' => 'active', 'started_at' => now()->subMinute(), 'answered_at' => now()->subMinute()],
            ['call_id' => $call, 'leg_ref' => 'PJSIP/1005-000000c5', 'state' => 'active', 'started_at' => now()->subMinute(), 'answered_at' => now()->subMinute()],
        ]);
        $this->asMember($agent);
        $this->putJson('/api/v1/organizations/'.$org->id.'/softphone/call-state', ['phase' => 'connected'])->assertOk();
        $this->asMember($super);
        // A call without a transfer is an ordinary call.
        $this->assertNull($this->getJson($path)->assertOk()->json('data.agents.0.three_way_seconds'));

        // The transfer is consulting and the person has not joined yet: still an ordinary call.
        Cache::put('warm:'.$org->id.':'.$call, ['room' => 'c-abc', 'extension' => '1006', 'consult' => 'PJSIP/1006-', 'merged' => false, 'hidden' => false], 600);
        $this->assertNull($this->getJson($path)->assertOk()->json('data.agents.0.three_way_seconds'));

        // The person transferred to answers and joins the room: the agent is in a 3-way and the timer starts.
        Cache::put('confbridge:c-abc', ['PJSIP/trk-1-2-3-4-000000c4', 'PJSIP/1005-000000c5', 'PJSIP/1006-000000c6'], 600);
        $this->assertSame(0, $this->getJson($path)->assertOk()->json('data.agents.0.three_way_seconds'));
        Cache::put('three_way_since:'.$org->id.':'.$call, now()->subSeconds(25)->timestamp, 600);
        $this->assertGreaterThanOrEqual(25, $this->getJson($path)->assertOk()->json('data.agents.0.three_way_seconds'));

        // The transfer ends (cancelled or finished): back to an ordinary call, and the timer is forgotten.
        Cache::forget('warm:'.$org->id.':'.$call);
        $this->assertNull($this->getJson($path)->assertOk()->json('data.agents.0.three_way_seconds'));
        $this->assertFalse(Cache::has('three_way_since:'.$org->id.':'.$call));
    }

    public function test_the_ready_timer_counts_from_the_last_call_end_or_saved_disposition(): void
    {
        [$super, $org] = $this->member();
        $agent = User::create(['email' => Str::uuid().'@example.test', 'name' => 'Free agent', 'password' => Str::random(36), 'platform_role' => 'agent'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $agent->id, 'role' => 'viewer', 'agent_paused' => false, 'agent_status_at' => now()->subHour()]);
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $agent->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        DB::table('configuration_records')->insert(['organization_id' => $org->id, 'kind' => 'extension-profiles', 'name' => 'Line 1001', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            'fields' => json_encode(['assigned_user_id' => $agent->id, 'number' => '1001', 'status' => 'Active', 'softphone' => 'Yes'])]);
        $this->asMember($super);
        $path = '/api/v1/organizations/'.$org->id.'/monitoring/realtime';
        $this->assertGreaterThan(3500, $this->getJson($path)->assertOk()->json('data.agents.0.seconds'));

        $call = DB::table('call_records')->insertGetId(['organization_id' => $org->id, 'correlation_id' => 'e1', 'state' => 'completed', 'direction' => 'inbound', 'started_at' => now()->subMinutes(5),
            'last_event_at' => now(), 'leg_count' => 1, 'has_gaps' => false]);
        DB::table('call_legs')->insert(['call_id' => $call, 'leg_ref' => 'PJSIP/1001-0000000a', 'state' => 'completed', 'started_at' => now()->subMinutes(5), 'answered_at' => now()->subMinutes(4), 'ended_at' => now()->subSeconds(20)]);
        $this->assertLessThan(40, $this->getJson($path)->assertOk()->json('data.agents.0.seconds'));

        DB::table('softphone_calls')->insert(['organization_id' => $org->id, 'user_id' => $agent->id, 'client_ref' => (string) Str::uuid(), 'direction' => 'inbound', 'number' => '1', 'outcome' => 'completed',
            'duration_seconds' => 5, 'started_at' => now()->subMinute(), 'created_at' => now()->subSeconds(3)]);
        $this->assertLessThan(10, $this->getJson($path)->assertOk()->json('data.agents.0.seconds'));
    }

    public function test_managers_are_not_listed_agents_show_their_user_group_and_a_ringing_call_names_its_bot(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $path = '/api/v1/organizations/'.$org->id.'/monitoring/realtime';
        $med = $this->postJson('/api/v1/organizations/'.$org->id.'/campaigns', ['code' => 'MED', 'name' => 'Medicare', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $group = $this->postJson('/api/v1/organizations/'.$org->id.'/campaigns', ['code' => 'JR', 'name' => 'JR verifier', 'kind' => 'outreach', 'parent_id' => $med])->assertCreated()->json('data.id');
        $role = \App\Modules\Identity\PlatformRole::query()->firstOrNew(['name_key' => 'campaign admin']);
        $role->name = 'Campaign Admin';
        $role->save();
        $join = function (string $name, array $attributes, int $campaign) use ($org): void {
            $user = User::create(['email' => Str::uuid().'@example.test', 'name' => $name, 'password' => Str::random(36), ...$attributes])->refresh();
            DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => 'viewer', 'agent_paused' => false]);
            DB::table('campaign_assignments')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'campaign_id' => $campaign, 'created_at' => now()]);
            DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        };
        $join('Steve', ['platform_role' => 'custom', 'platform_role_id' => $role->id], $med);
        $join('Ali', ['platform_role' => 'agent'], $group);

        $rows = $this->getJson($path)->assertOk()->assertJsonPath('data.live.agents_logged_in', 1)->json('data.agents');
        $this->assertSame(['Ali'], array_column($rows, 'user'));
        $this->assertSame('Medicare', $rows[0]['campaign']);
        $this->assertSame('JR verifier', $rows[0]['in_groups']);

        DB::table('voice_bots')->insert(['organization_id' => $org->id, 'campaign_id' => $med, 'name' => 'Ava bot', 'mode' => 'auto_dial', 'did' => '15550001234', 'ip' => '203.0.113.9', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('auto_dial_attempts')->insert(['organization_id' => $org->id, 'campaign_id' => $med, 'number' => '15551230000', 'outcome' => 'placed', 'created_at' => now()]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.ringing_calls.0.bot', 'Ava bot');
    }
}
