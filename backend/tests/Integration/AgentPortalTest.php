<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AgentPortalTest extends WorkspaceTestCase
{
    public function test_agent_role_is_confined_and_group_restrictions_are_enforced(): void
    {
        [$super, $workspace] = $this->member();
        [$admin, $other] = $this->member('owner', 'operator');
        $workspace->members()->attach($admin, ['role' => 'manager']);
        $root = '/api/v1/organizations/';
        $base = $root.$workspace->id;
        $portal = $base.'/agent-portal';
        $users = '/api/v1/identity/users';
        $calls = $base.'/softphone/calls';
        $this->asMember($admin);
        $foreignTeam = $this->createGroup($root.$other->id);
        $group = $this->createGroup($base, ['manual_dial', 'transfer', 'hangup', 'callback_disposition', 'call_history']);
        $codes = $base.'/configuration/disposition-codes';
        $callbackIds = [];
        foreach ([['category' => 'Callback'], ['category' => 'Contact', 'callback' => 'Yes']] as $i => $fields) {
            $callbackIds[] = $this->postJson($codes, ['name' => 'Follow up '.$i, 'fields' => $fields + ['code' => 'CB'.$i, 'position' => 1]])
                ->assertCreated()->json('data.id');
        }
        $values = ['name' => 'Synthetic Agent', 'email' => Str::uuid().'@goconnectivo.com', 'password' => Str::random(32), 'role' => 'agent'];
        $this->postJson($users, $values)->assertUnprocessable();
        $this->postJson($users, $values + ['organization_id' => $workspace->id, 'team_id' => $foreignTeam])->assertUnprocessable();
        $this->assertDatabaseMissing('users', ['email' => $values['email']]);

        $agent = $this->postJson($users, $values + ['organization_id' => $workspace->id, 'team_id' => $group])
            ->assertCreated()->assertJsonPath('data.role', 'agent')->json('data.id');
        $this->getJson($users)->assertOk()->assertJsonFragment(['id' => $agent]); // an Admin sees everybody of the workspace, shared campaign or not
        $campaign = DB::table('campaigns')->insertGetId(['organization_id' => $workspace->id, 'code' => 'AGENTS', 'name' => 'Agents', 'kind' => 'service', 'provider_key' => 'agents', 'current_version' => 0]);
        foreach ([$admin->id, $agent] as $member) {
            DB::table('campaign_assignments')->insert(['organization_id' => $workspace->id, 'user_id' => $member, 'campaign_id' => $campaign, 'created_at' => now()]);
        }
        $this->getJson($users)->assertOk()->assertJsonFragment(['id' => $agent])->assertJsonMissing(['id' => $super->id]);
        $this->getJson($portal)->assertForbidden();
        $this->patchJson($base.'/memberships/'.$super->id.'/agent-group', ['team_id' => $group])->assertForbidden();
        $this->patchJson($base.'/memberships/'.$agent.'/agent-group', ['team_id' => $foreignTeam])->assertNotFound();

        $this->asMember(User::findOrFail($agent));
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.permissions', ['agent-portal.read', 'softphone.read']);
        $this->getJson('/api/v1/organizations')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson($portal)->assertOk()->assertJsonPath('data.group.id', $group)->assertJsonPath('data.permissions', ['inbound_calls', 'pause', 'threeway', 'record'])
            ->assertJsonPath('data.campaigns', [['id' => $campaign, 'name' => 'Agents']]); // the header tells the agent which campaign they are in
        $this->getJson($root.$other->id.'/agent-portal')->assertNotFound();
        foreach ([$users, '/api/v1/identity/roles', $base.'/campaigns', $base.'/teams', $base.'/overview'] as $url) {
            $this->getJson($url)->assertForbidden();
        }
        $this->patchJson($base.'/memberships/'.$agent.'/agent-group', ['team_id' => null])->assertForbidden();
        $this->postJson($base.'/softphone/dial', ['destination' => '+12025550109'])->assertForbidden();
        $this->getJson($base.'/softphone/webrtc')->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.password', null); // live calling is off in tests
        foreach (['manual_dial', 'transfer', 'hangup'] as $action) {
            $this->postJson($portal.'/actions', ['action' => $action])->assertForbidden();
        }
        $this->putJson($portal.'/presence', ['paused' => true])->assertOk()->assertJsonPath('data.paused', true)->assertJsonPath('data.campaigns.0.name', 'Agents');
        $this->postJson($portal.'/actions', ['action' => 'inbound_calls'])->assertConflict();
        $this->putJson($portal.'/presence', ['paused' => false])->assertOk()->assertJsonPath('data.paused', false);
        $this->postJson($portal.'/actions', ['action' => 'inbound_calls'])->assertOk()->assertJsonPath('data.mode', 'simulation');
        $this->getJson($calls)->assertForbidden();
        $this->getJson($base.'/softphone/dispositions')->assertOk()->assertJsonCount(0, 'data');
        $input = ['client_ref' => (string) Str::uuid(), 'direction' => 'inbound', 'number' => '109', 'outcome' => 'completed',
            'duration_seconds' => 3, 'started_at' => '2026-12-08T09:00:00Z', 'disposition' => null, 'notes' => null, 'transferred_to' => null];
        foreach ([['direction' => 'outbound'], ['transferred_to' => '108'], ['disposition' => 'callback_requested'],
            ['outcome' => 'declined', 'duration_seconds' => 0]] as $change) {
            $this->postJson($calls, $change + $input)->assertForbidden();
        }
        $saved = $this->postJson($calls, $input)->assertCreated()->assertJsonPath('data.mode', 'simulation')->json('data.id');
        foreach ($callbackIds as $id) {
            $this->postJson($calls, ['client_ref' => (string) Str::uuid(), 'disposition_id' => $id] + $input)->assertUnprocessable();
        }

        $this->asMember($admin);
        $this->patchJson($base.'/teams/'.$group, ['dialer_restrictions' => ['pause']])->assertOk();
        $this->asMember(User::findOrFail($agent));
        $this->getJson($calls)->assertForbidden(); // personal call history is closed for every agent
        self::assertNotNull($saved);
        $this->getJson($base.'/softphone/dispositions')->assertOk()->assertJsonCount(2, 'data');
        $this->putJson($portal.'/presence', ['paused' => true])->assertForbidden();
        // With manual dial allowed the agent passes authorization; only the missing extension stops the call.
        $this->postJson($base.'/softphone/dial', ['destination' => '+12025550109'])->assertUnprocessable();

        $this->asMember($admin);
        $this->patchJson($base.'/memberships/'.$agent.'/agent-group', ['team_id' => null])
            ->assertOk()->assertJsonPath('data.team_id', null)->assertJsonPath('data.role', 'viewer');
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'membership.agent_group.updated', 'resource_id' => $agent]);
        $this->asMember(User::findOrFail($agent));
        $this->getJson($portal)->assertOk()->assertJsonPath('data.group', null);
        $this->postJson($portal.'/actions', ['action' => 'manual_dial'])->assertOk();
    }

    private function createGroup(string $base, array $restrictions = []): int
    {
        $branch = $this->postJson($base.'/branches', ['name' => 'Training branch'])->assertCreated()->json('data.id');
        return $this->postJson($base.'/teams', ['name' => 'Training group', 'branch_id' => $branch,
            'description' => 'Synthetic queue training', 'dialer_restrictions' => $restrictions])
            ->assertCreated()->assertJsonPath('data.dialer_restrictions', $restrictions)->json('data.id');
    }
}
