<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

final class CampaignAccessTest extends WorkspaceTestCase
{
    public function test_members_only_see_assigned_campaigns_and_their_sub_campaigns(): void
    {
        [$super, $org] = $this->member('owner', 'admin');
        [$admin] = $this->member('owner', 'operator');
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $admin->id, 'role' => 'owner']);
        $base = '/api/v1/organizations/'.$org->id;

        $this->asMember($super);
        $fe = $this->postJson($base.'/campaigns', ['code' => 'FE', 'name' => 'FE', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $sub = $this->postJson($base.'/campaigns', ['code' => 'FE-A', 'name' => 'FE morning', 'kind' => 'outreach', 'parent_id' => $fe])->json('data.id');
        $medicare = $this->postJson($base.'/campaigns', ['code' => 'MED', 'name' => 'Medicare', 'kind' => 'outreach'])->json('data.id');
        $this->getJson($base.'/campaigns')->assertOk()->assertJsonCount(3, 'data');

        // No assignment: no campaign data at all.
        $this->asMember($admin);
        $this->getJson($base.'/campaigns')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($base.'/campaigns/'.$fe.'/comparison')->assertNotFound();
        $this->getJson($base.'/overview')->assertOk()->assertJsonPath('data.metrics.campaigns', 0);

        $this->asMember($super);
        $this->putJson($base.'/campaign-assignments/'.$admin->id, ['campaign_ids' => [$fe]])
            ->assertOk()->assertJsonPath('data.campaign_ids', [$fe]);
        $this->getJson($base.'/campaign-assignments')->assertOk()->assertJsonPath('data.0.campaign_name', 'FE');

        // Assigned to FE: FE and its sub-campaign, never Medicare.
        $this->asMember($admin);
        $this->getJson($base.'/campaigns')->assertOk()->assertJsonCount(2, 'data')->assertDontSee('Medicare');
        $this->getJson($base.'/campaigns/'.$sub.'/comparison')->assertOk();
        $this->getJson($base.'/campaigns/'.$medicare.'/comparison')->assertNotFound();
        $this->patchJson($base.'/campaigns/'.$medicare, ['name' => 'Renamed'])->assertNotFound();
        $this->getJson($base.'/campaigns/'.$medicare.'/versions')->assertNotFound();
        $this->postJson($base.'/campaigns', ['code' => 'MED-X', 'name' => 'Sneaky', 'kind' => 'outreach', 'parent_id' => $medicare])->assertNotFound();
        $this->getJson($base.'/overview')->assertOk()->assertJsonPath('data.metrics.campaigns', 2);
        $this->getJson($base.'/campaign-assignments')->assertOk()->assertDontSee('Medicare');

        // A campaign the member creates is theirs immediately.
        $own = $this->postJson($base.'/campaigns', ['code' => 'OWN', 'name' => 'Own campaign', 'kind' => 'service'])->assertCreated()->json('data.id');
        $this->getJson($base.'/campaigns')->assertJsonCount(3, 'data');
        $this->assertDatabaseHas('campaign_assignments', ['user_id' => $admin->id, 'campaign_id' => $own]);

        // Lead lists linked to another campaign are hidden; unlinked lists stay visible.
        $hidden = DB::table('lead_lists')->insertGetId(['organization_id' => $org->id, 'name' => 'Medicare leads', 'fields' => '[]']);
        $open = DB::table('lead_lists')->insertGetId(['organization_id' => $org->id, 'name' => 'Shared leads', 'fields' => '[]']);
        DB::table('configuration_records')->insert(['organization_id' => $org->id, 'kind' => 'list-preferences', 'name' => (string) $hidden,
            'fields' => json_encode(['campaign_id' => $medicare]), 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson($base.'/lead-lists')->assertOk()->assertSee('Shared leads')->assertDontSee('Medicare leads');
        $this->getJson($base.'/lead-lists/'.$hidden.'/records')->assertNotFound();
        $this->getJson($base.'/lead-lists/'.$open.'/records')->assertOk();
    }

    public function test_assignment_changes_are_scoped_validated_and_keep_campaigns_the_editor_cannot_see(): void
    {
        [$super, $org] = $this->member('owner', 'admin');
        [$editor] = $this->member('owner', 'operator');
        [$target] = $this->member('owner', 'agent');
        [$peer] = $this->member('owner', 'operator');
        [$viewer] = $this->member('viewer', 'auditor');
        [, $other] = $this->member('owner', 'admin');
        foreach ([[$editor, 'owner'], [$target, 'owner'], [$peer, 'owner'], [$viewer, 'viewer']] as [$user, $role]) {
            DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => $role]);
        }
        $base = '/api/v1/organizations/'.$org->id;
        $this->asMember($super);
        $a = $this->postJson($base.'/campaigns', ['code' => 'A', 'name' => 'Alpha', 'kind' => 'outreach'])->json('data.id');
        $b = $this->postJson($base.'/campaigns', ['code' => 'B', 'name' => 'Bravo', 'kind' => 'outreach'])->json('data.id');
        $foreign = $this->postJson('/api/v1/organizations/'.$other->id.'/campaigns', ['code' => 'F', 'name' => 'Foreign', 'kind' => 'service'])->json('data.id');
        $this->putJson($base.'/campaign-assignments/'.$editor->id, ['campaign_ids' => [$a]])->assertOk();
        $this->putJson($base.'/campaign-assignments/'.$target->id, ['campaign_ids' => [$a, $b]])->assertOk();
        $this->putJson($base.'/campaign-assignments/'.$target->id, ['campaign_ids' => [$foreign]])->assertUnprocessable();
        $this->putJson($base.'/campaign-assignments/'.$target->id, ['campaign_ids' => ['1']])->assertUnprocessable();
        $this->putJson($base.'/campaign-assignments/'.$target->id, ['campaign_ids' => [$a], 'extra' => true])->assertUnprocessable();
        [$stranger] = $this->member();
        $this->putJson($base.'/campaign-assignments/'.$stranger->id, ['campaign_ids' => [$a]])->assertNotFound();

        // The editor sees only Alpha: clearing removes Alpha but keeps Bravo, which they cannot see or grant.
        $this->asMember($editor);
        $this->putJson($base.'/campaign-assignments/'.$target->id, ['campaign_ids' => [$b]])->assertUnprocessable();
        $this->putJson($base.'/campaign-assignments/'.$target->id, ['campaign_ids' => []])->assertOk()->assertJsonPath('data.campaign_ids', [$b]);
        // An Admin assigns agents and custom-role users only, not other Admins.
        $this->putJson($base.'/campaign-assignments/'.$peer->id, ['campaign_ids' => [$a]])->assertForbidden();

        $this->asMember($viewer);
        $this->putJson($base.'/campaign-assignments/'.$target->id, ['campaign_ids' => []])->assertForbidden();
        $this->getJson($base.'/campaign-assignments')->assertForbidden();
        $this->asMember($editor);
        $this->getJson('/api/v1/organizations/'.$other->id.'/campaign-assignments')->assertNotFound();
    }

    public function test_the_release_backfill_keeps_existing_members_working_without_restricting_anyone_else(): void
    {
        [$super, $org] = $this->member('owner', 'admin');
        [$operator] = $this->member('owner', 'operator');
        [$agent] = $this->member('owner', 'agent');
        foreach ([$operator, $agent] as $user) {
            DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => 'owner']);
        }
        $base = '/api/v1/organizations/'.$org->id;
        $this->asMember($super);
        $fe = $this->postJson($base.'/campaigns', ['code' => 'FE', 'name' => 'FE', 'kind' => 'outreach'])->json('data.id');
        $group = $this->postJson($base.'/campaigns', ['code' => 'FE-A', 'name' => 'FE group', 'kind' => 'outreach', 'parent_id' => $fe])->json('data.id');
        $old = $this->postJson($base.'/campaigns', ['code' => 'OLD', 'name' => 'Old', 'kind' => 'outreach'])->json('data.id');
        $this->deleteJson($base.'/campaigns/'.$old)->assertOk();
        DB::table('campaign_assignments')->where('organization_id', $org->id)->delete();

        $migration = require base_path('database/migrations/2026_12_09_000300_create_campaign_assignments.php');
        $migration->backfill();
        $migration->backfill(); // idempotent

        $rows = fn (int $user) => DB::table('campaign_assignments')->where('organization_id', $org->id)->where('user_id', $user)->pluck('campaign_id')->all();
        $this->assertSame([$fe], $rows($operator->id)); // live top-level campaign only; the group comes with it
        $this->assertSame([$fe], $rows($agent->id));
        $this->assertSame([], $rows($super->id)); // Super Admin is never restricted
        $this->asMember($operator);
        $this->getJson($base.'/campaigns')->assertOk()->assertJsonCount(2, 'data')->assertSee('FE group');
        $this->assertNotContains($old, $rows($operator->id));
        $this->assertNotContains($group, $rows($operator->id));
    }
}
