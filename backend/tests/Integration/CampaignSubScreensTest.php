<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CampaignSubScreensTest extends WorkspaceTestCase
{
    private function agent(int $org, string $name): User
    {
        $id = $this->postJson('/api/v1/identity/users', ['name' => $name, 'email' => Str::lower($name).'.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Agent-12345678', 'role' => 'agent', 'organization_id' => $org])->assertCreated()->json('data.id');

        return User::find($id);
    }

    public function test_campaign_statuses_and_hot_keys_become_the_agents_wrap_up_dispositions(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id.'/campaigns';
        $statuses = [
            ['status' => 'SALEX', 'status_name' => 'Sale made', 'selectable' => 'Y', 'sale' => 'Y', 'completed' => 'Y'],
            ['status' => 'HIDE', 'status_name' => 'System only', 'selectable' => 'N'],
            ['status' => 'CBK', 'status_name' => 'Call back', 'selectable' => 'Y', 'scheduled_callback' => 'Y'],
        ];
        $id = $this->postJson($base, ['code' => 'STAT', 'name' => 'Statuses', 'kind' => 'outreach', 'options' => ['vicidial_tables' => [
            'statuses' => $statuses, 'hotkeys' => [['hotkey' => '1', 'status' => 'SALEX']]]]])->assertCreated()->json('data.id');
        DB::table('configuration_records')->insert(['organization_id' => $org->id, 'kind' => 'disposition-codes', 'name' => 'Hand made',
            'fields' => json_encode(['code' => 'HAND', 'category' => 'Other', 'position' => 9, 'campaign_id' => $id]), 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $mine = $this->agent($org->id, 'Mine');
        $other = $this->agent($org->id, 'Other');
        $this->putJson('/api/v1/organizations/'.$org->id.'/campaign-assignments/'.$mine->id, ['campaign_ids' => [$id]])->assertOk();

        $record = DB::table('configuration_records')->where('kind', 'disposition-codes')->whereRaw("fields->>'code' = 'SALEX'")->whereNull('deleted_at')->first();
        $fields = json_decode($record->fields, true);
        $this->assertSame(['Sale', 'Yes', 'Yes', '1', $id], [$fields['category'], $fields['sale'], $fields['finished'], $fields['shortcut'], $fields['campaign_id']]);

        $this->asMember($mine);
        $list = collect($this->getJson('/api/v1/organizations/'.$org->id.'/softphone/dispositions')->assertOk()->json('data'))->keyBy('label');
        $this->assertSame('1', $list['Sale made']['shortcut']);
        $this->assertArrayNotHasKey('System only', $list->all());
        $this->asMember($other);
        $this->assertNotContains('Sale made', array_column($this->getJson('/api/v1/organizations/'.$org->id.'/softphone/dispositions')->assertOk()->json('data'), 'label'));

        // Removing a status removes its disposition; the hand-made one stays.
        $this->asMember($super);
        $row = collect($this->getJson($base.'?per_page=100')->json('data'))->firstWhere('id', $id);
        $options = $row['configuration']['options'];
        $options['vicidial_tables']['statuses'] = [$statuses[2]];
        $options['vicidial_tables']['hotkeys'] = [];
        $this->patchJson($base.'/'.$id, ['expected_revision' => $row['configuration']['revision'], 'options' => $options])->assertOk();
        $live = DB::table('configuration_records')->where('kind', 'disposition-codes')->whereNull('deleted_at')
            ->whereRaw("(fields->>'campaign_id')::bigint = ?", [$id])->pluck('name')->sort()->values()->all();
        $this->assertSame(['Call back', 'Hand made'], $live);
    }

    public function test_campaign_pause_codes_are_offered_enforced_and_shown_in_live_monitoring(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id.'/campaigns';
        $id = $this->postJson($base, ['code' => 'PAUS', 'name' => 'Pauses', 'kind' => 'outreach', 'options' => [
            'vicidial' => ['agent_pause_codes_active' => 'FORCE'],
            'vicidial_tables' => ['pause_codes' => [['pause_code' => 'LUNCH', 'pause_code_name' => 'Lunch', 'billable' => 'NO', 'require_mgr_approval' => 'NO']]]]])->assertCreated()->json('data.id');
        $agent = $this->agent($org->id, 'Pauser');
        $this->putJson('/api/v1/organizations/'.$org->id.'/campaign-assignments/'.$agent->id, ['campaign_ids' => [$id]])->assertOk();

        $this->asMember($agent);
        $presence = '/api/v1/organizations/'.$org->id.'/softphone/presence';
        $this->getJson('/api/v1/organizations/'.$org->id.'/softphone/pause-codes')->assertOk()
            ->assertJsonPath('data.required', true)->assertJsonPath('data.codes.0.code', 'LUNCH');
        $this->putJson($presence, ['paused' => true])->assertStatus(422);
        $this->putJson($presence, ['paused' => true, 'pause_code' => 'NOPE'])->assertStatus(422);
        $this->putJson($presence, ['paused' => true, 'pause_code' => 'lunch'])->assertOk()->assertJsonPath('data.pause_code', 'LUNCH');

        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $agent->id, 'payload' => '', 'last_activity' => time()]);
        $this->asMember($super);
        $row = collect($this->getJson('/api/v1/organizations/'.$org->id.'/monitoring/realtime')->assertOk()->json('data.agents'))->firstWhere('user', 'Pauser');
        $this->assertSame(['PAUSED', 'LUNCH'], [$row['status'], $row['pause_code']]);

        $this->asMember($agent);
        $this->putJson($presence, ['paused' => false])->assertOk()->assertJsonPath('data.pause_code', null);

        // The Agent portal's own pause button follows the same rule.
        $portal = '/api/v1/organizations/'.$org->id.'/agent-portal/presence';
        $this->putJson($portal, ['paused' => true])->assertStatus(422);
        $this->putJson($portal, ['paused' => true, 'pause_code' => 'LUNCH'])->assertOk()->assertJsonPath('data.paused', true);
        $this->assertSame('LUNCH', DB::table('organization_memberships')->where('user_id', $agent->id)->value('agent_pause_code'));
        $this->putJson($portal, ['paused' => false])->assertOk();
    }
}
