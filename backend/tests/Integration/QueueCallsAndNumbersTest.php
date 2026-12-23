<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class QueueCallsAndNumbersTest extends WorkspaceTestCase
{
    public function test_the_user_list_shows_assigned_numbers_and_the_queue_setting_and_the_web_phone_lists_waiting_calls(): void
    {
        [$super, $org] = $this->member('owner', 'admin');
        [$outsider, $other] = $this->member();
        $tag = 'qn'.Str::lower(Str::random(6));
        $agent = User::create(['name' => 'Agent '.$tag, 'email' => $tag.'@example.test', 'password' => Str::random(40), 'platform_role' => 'agent'])->refresh();
        $branch = DB::table('organization_branches')->insertGetId(['organization_id' => $org->id, 'name' => 'Main']);
        $team = DB::table('organization_teams')->insertGetId(['organization_id' => $org->id, 'branch_id' => $branch, 'name' => 'Sales']);
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $agent->id, 'role' => 'viewer', 'team_id' => $team]);
        $did = fn (string $name, string $number) => DB::table('inbound_destinations')->insertGetId(['organization_id' => $org->id, 'code' => 'did:+'.$number, 'name' => $name, 'kind' => 'did', 'status' => 'approved']);
        $sales = $did('Sales line', '15550100');
        $direct = $did('Direct line', '15550101');
        DB::table('inbound_destinations')->insert(['organization_id' => $org->id, 'code' => 'did:+15550102', 'name' => 'Unassigned line', 'kind' => 'did', 'status' => 'approved']);
        DB::table('organization_teams')->where('id', $team)->update(['did_ids' => json_encode([$sales])]);
        $line = ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'extension-profiles', 'name' => 'Line 1001', 'version' => 1,
            'fields' => ['assigned_user_id' => $agent->id, 'softphone' => 'Yes', 'status' => 'Active', 'number' => '1001']]);
        ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'did-preferences', 'name' => (string) $direct, 'version' => 1,
            'fields' => ['route_type' => 'extension', 'route_id' => $line->id, 'active' => true]]);

        $this->asMember($super);
        $row = collect($this->getJson('/api/v1/identity/users?search='.$tag)->assertOk()->json('data'))->firstWhere('id', $agent->id);
        self::assertTrue($row['receives_queue_calls']);
        self::assertSame(['Sales line', 'Direct line'], array_column($row['dids'], 'name'));
        self::assertSame(['group', 'extension'], array_column($row['dids'], 'via'));
        self::assertSame('+15550100', $row['dids'][0]['number']);

        // A person's queue setting is changed by a manager, audited, and validated.
        $this->patchJson('/api/v1/identity/users/'.$agent->id, ['receives_queue_calls' => 'no'])->assertUnprocessable();
        $this->patchJson('/api/v1/identity/users/'.$agent->id, [])->assertUnprocessable();

        // Waiting calls: inbound, active, unanswered, with a queue, of this organization only.
        $call = fn (int $tenant, string $queue) => DB::table('call_records')->insertGetId(['organization_id' => $tenant, 'correlation_id' => (string) Str::uuid(), 'direction' => 'inbound',
            'queue_code' => $queue, 'state' => 'active', 'has_gaps' => false, 'leg_count' => 1, 'customer_number' => '+12092592594', 'started_at' => now()->subSeconds(90), 'last_event_at' => now()]);
        $waiting = $call($org->id, 'sales');
        $answered = $call($org->id, 'sales');
        DB::table('call_legs')->insert(['call_id' => $answered, 'leg_ref' => 'a', 'state' => 'active', 'started_at' => now()->subSeconds(80), 'answered_at' => now()->subSeconds(70)]);
        $call($other->id, 'foreign');
        $this->asMember($agent);
        // An outside call that is still ringing one extension directly (no queue) is listed too; a finished ring is not.
        $direct = DB::table('call_records')->insertGetId(['organization_id' => $org->id, 'correlation_id' => (string) Str::uuid(), 'direction' => 'inbound', 'state' => 'active', 'has_gaps' => false, 'leg_count' => 1, 'customer_number' => '12059478503', 'started_at' => now()->subSeconds(5), 'last_event_at' => now()]);
        DB::table('call_legs')->insert(['call_id' => $direct, 'leg_ref' => 'PJSIP/trk-1-2-3-4-0000000a', 'state' => 'active', 'started_at' => now()]);
        DB::table('call_legs')->insert(['call_id' => $direct, 'leg_ref' => 'PJSIP/1001-0000000b', 'state' => 'active', 'started_at' => now()]);
        // A call ringing somebody else's extension is never shown to this agent, so they cannot take it.
        $elsewhere = DB::table('call_records')->insertGetId(['organization_id' => $org->id, 'correlation_id' => (string) Str::uuid(), 'direction' => 'inbound', 'state' => 'active', 'has_gaps' => false, 'leg_count' => 1, 'customer_number' => '12059478504', 'started_at' => now(), 'last_event_at' => now()]);
        DB::table('call_legs')->insert(['call_id' => $elsewhere, 'leg_ref' => 'PJSIP/1002-0000000c', 'state' => 'active', 'started_at' => now()]);
        $queue = $this->getJson('/api/v1/organizations/'.$org->id.'/softphone/queue')->assertOk()->assertJsonPath('data.receives', true)->assertJsonPath('data.total', 2)
            ->assertJsonCount(2, 'data.calls')->assertJsonPath('data.calls.0.id', $waiting)->assertJsonPath('data.calls.0.queue', 'sales')->assertJsonPath('data.calls.1.id', $direct);
        self::assertGreaterThanOrEqual(89, $queue->json('data.calls.0.waiting_seconds'));
        self::assertStringNotContainsString('2092592594', $queue->getContent());

        $this->asMember($super);
        $this->patchJson('/api/v1/identity/users/'.$agent->id, ['receives_queue_calls' => false])->assertOk();
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'identity.user.queue_calls.changed', 'resource_id' => (string) $agent->id]);
        $row = collect($this->getJson('/api/v1/identity/users?search='.$tag)->json('data'))->firstWhere('id', $agent->id);
        self::assertFalse($row['receives_queue_calls']);
        $this->asMember($agent->refresh());
        $this->getJson('/api/v1/organizations/'.$org->id.'/softphone/queue')->assertOk()->assertJsonPath('data.receives', false)->assertJsonCount(0, 'data.calls');
        $this->asMember($outsider);
        $this->getJson('/api/v1/organizations/'.$org->id.'/softphone/queue')->assertNotFound();
    }

    public function test_how_an_inbound_call_is_answered_is_set_per_person_and_new_people_connect_directly(): void
    {
        [$super, $org] = $this->member('owner', 'admin');
        $tag = 'ia'.Str::lower(Str::random(6));
        $agent = User::create(['name' => 'Agent '.$tag, 'email' => $tag.'@example.test', 'password' => Str::random(40), 'platform_role' => 'agent'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $agent->id, 'role' => 'viewer']);
        $this->asMember($super);
        $row = collect($this->getJson('/api/v1/identity/users?search='.$tag)->assertOk()->json('data'))->firstWhere('id', $agent->id);
        self::assertSame('direct', $row['inbound_answer'], 'a new person connects calls directly by default');
        $this->patchJson('/api/v1/identity/users/'.$agent->id, ['inbound_answer' => 'sometimes'])->assertUnprocessable();
        $this->patchJson('/api/v1/identity/users/'.$agent->id, ['inbound_answer' => 'ring'])->assertOk();
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'identity.user.inbound_answer.changed', 'resource_id' => (string) $agent->id]);
        $row = collect($this->getJson('/api/v1/identity/users?search='.$tag)->json('data'))->firstWhere('id', $agent->id);
        self::assertSame('ring', $row['inbound_answer']);
        $this->asMember($agent->refresh());
        $this->getJson('/api/v1/organizations/'.$org->id.'/softphone/campaign-settings')->assertOk()->assertJsonPath('data.inbound_answer', 'ring');
    }
}
