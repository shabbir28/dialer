<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Campaign settings that restrict what an agent may do: manual call time check, manual daily limit, lead search, recording. */
final class CampaignManualControlsTest extends WorkspaceTestCase
{
    /** @return array{0: User, 1: User, 2: int, 3: string} Super Admin, agent working the campaign, organization, base url */
    private function agent(array $vicidial, string $role = 'team_lead'): array
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id;
        $campaign = $this->postJson($base.'/campaigns', ['code' => 'CTL', 'name' => 'Controls', 'kind' => 'outreach', 'options' => ['vicidial' => $vicidial]])->assertCreated()->json('data.id');
        if ($role === 'admin') {
            $agent = User::create(['email' => Str::uuid().'@example.test', 'name' => 'Viewer admin', 'password' => Str::random(36), 'platform_role' => 'admin'])->refresh();
            DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $agent->id, 'role' => 'viewer']);
        } else {
            $agent = User::find($this->postJson('/api/v1/identity/users', ['name' => 'Agent', 'email' => 'agent.'.Str::lower(Str::random(6)).'@goconnectivo.com',
                'password' => 'Lead-12345678', 'role' => $role, 'organization_id' => $org->id])->assertCreated()->json('data.id'));
        }
        $this->putJson($base.'/campaign-assignments/'.$agent->id, ['campaign_ids' => [$campaign]])->assertOk();

        return [$super, $agent, $org->id, $base];
    }

    public function test_manual_dial_call_time_check_and_the_manual_daily_limit(): void
    {
        Carbon::setTestNow('2026-12-14 15:00:00 UTC');   // 09:00 Central, 07:00 Pacific
        try {
            [$super, $agent, $org] = $this->agent(['manual_dial_call_time_check' => 'ENABLED', 'local_call_time' => 'OFFICE', 'daily_limit_manual' => 'COUNT_AND_RESTRICT', 'daily_call_count_limit' => '2']);
            DB::table('call_times')->insert(['organization_id' => $org, 'kind' => 'call', 'code' => 'OFFICE', 'name' => 'Office', 'default_start' => 900, 'default_stop' => 1700,
                'days' => '{}', 'state_rules' => '[]', 'holiday_rules' => '[]', 'revision' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $list = DB::table('lead_lists')->insertGetId(['organization_id' => $org, 'name' => 'L', 'fields' => '[]']);
            foreach ([['2145550001', 'TX'], ['3105550002', 'CA']] as [$phone, $state]) {
                DB::table('lead_records')->insert(['organization_id' => $org, 'list_id' => $list, 'subject_ref' => 'sub_'.Str::lower(Str::random(8)),
                    'attributes' => json_encode(['phone_number' => $phone, 'state' => $state]), 'provenance' => 'lab']);
            }
            $settings = app(\App\Modules\Campaigns\CampaignSettings::class);
            $this->assertNull($settings->manualDialRefusal($agent, $org, '2145550001'), '09:00 in Texas is inside the call time');
            $this->assertStringContainsString('call time', (string) $settings->manualDialRefusal($agent, $org, '3105550002'), '07:00 in California is outside it');
            $this->assertNull($settings->manualDialRefusal($super, $org, '3105550002'), 'a Super Admin is not bound to a campaign');

            foreach ([1, 2] as $_) {
                DB::table('call_control_actions')->insert(['organization_id' => $org, 'call_id' => null, 'operation' => 'click-to-call', 'mode' => 'mock',
                    'parameters' => json_encode(['destination' => '2145550001', 'source' => 'softphone']), 'key_id' => null, 'created_at' => now()]);
            }
            $this->assertStringContainsString('2 times today', (string) $settings->manualDialRefusal($agent, $org, '2145550001'));
            Carbon::setTestNow('2026-12-15 15:00:00 UTC');
            $this->assertNull($settings->manualDialRefusal($agent, $org, '2145550001'), 'a new day starts the count again');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_recording_and_transfer_presets_follow_the_campaign(): void
    {
        [, $never, , $base] = $this->agent(['campaign_recording' => 'NEVER']);
        $this->asMember($never);
        $this->getJson($base.'/softphone/campaign-settings')->assertOk()->assertJsonPath('data.settings.recording_allowed', 'N')->assertJsonPath('data.settings.campaign_recording', 'NEVER');
        $this->postJson($base.'/softphone/recording', ['action' => 'pause'])->assertForbidden();

        [, $open, , $openBase] = $this->agent(['campaign_recording' => 'ONDEMAND', 'enable_xfer_presets' => 'ENABLED', 'xferconf_a_number' => '8300']);
        $this->asMember($open);
        $this->getJson($openBase.'/softphone/campaign-settings')->assertOk()->assertJsonPath('data.settings.recording_allowed', 'Y')
            ->assertJsonPath('data.settings.xferconf_a_number', '8300')->assertJsonPath('data.settings.enable_xfer_presets', 'ENABLED');
    }
}
