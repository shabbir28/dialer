<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class UserActivityTest extends WorkspaceTestCase
{
    private function lead(int $org): User
    {
        return User::find($this->postJson('/api/v1/identity/users', ['name' => 'Worker', 'email' => 'worker.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Worker-12345678', 'role' => 'team_lead', 'organization_id' => $org])->assertCreated()->json('data.id'));
    }

    public function test_user_stats_status_and_time_sheet_show_the_accounts_activity(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $worker = $this->lead($org->id);
        $today = now()->startOfDay();
        foreach ([['SALE', 60], ['SALE', 30], [null, 15]] as [$code, $seconds]) {
            DB::table('softphone_calls')->insert(['organization_id' => $org->id, 'user_id' => $worker->id, 'client_ref' => (string) Str::uuid(), 'direction' => 'outbound',
                'number' => '3055550101', 'outcome' => 'completed', 'duration_seconds' => $seconds, 'started_at' => $today->copy()->addHours(10),
                'disposition_snapshot' => $code ? json_encode(['id' => null, 'code' => $code, 'label' => $code]) : null, 'created_at' => now()]);
        }
        foreach ([['identity.session.signed_in', 9], ['identity.session.signed_out', 11]] as [$action, $hour]) {
            DB::table('identity_audit_events')->insert(['actor_id' => $worker->id, 'action' => $action, 'scope' => 'platform', 'resource_id' => (string) $worker->id,
                'request_id' => (string) Str::uuid(), 'created_at' => $today->copy()->addHours($hour)]);
        }
        DB::table('organization_memberships')->where('user_id', $worker->id)->update(['agent_paused' => true, 'agent_pause_code' => 'LUNCH']);
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $worker->id, 'payload' => '', 'last_activity' => time()]);
        $base = '/api/v1/identity/users/'.$worker->id;

        $stats = $this->getJson($base.'/stats')->assertOk()->json('data');
        $this->assertSame(['calls' => 3, 'seconds' => 105], $stats['total']);
        $this->assertSame(['status' => 'SALE', 'calls' => 2, 'seconds' => 90], $stats['statuses'][0]);
        $this->assertSame(['LOGIN', 'LOGOUT'], array_column($stats['sessions'], 'event'));
        $this->assertCount(3, $stats['calls']);

        $status = $this->getJson($base.'/status')->assertOk()->json('data');
        $this->assertTrue($status['signed_in']);
        $this->assertSame([true, 'LUNCH'], [$status['workspaces'][0]['paused'], $status['workspaces'][0]['pause_code']]);

        $day = $this->getJson($base.'/time-sheet')->assertOk()->json('data.days.0');
        $this->assertSame([1, 7200, 3, 105], [$day['sign_ins'], $day['logged_in_seconds'], $day['calls'], $day['talk_seconds']]);
        $this->getJson($base.'/time-sheet?from=2026-01-01&to=2026-03-01')->assertStatus(422);
    }

    public function test_the_members_own_user_settings_override_the_campaign_and_turn_features_off(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $worker = $this->lead($org->id);
        $this->putJson('/api/v1/identity/users/'.$worker->id.'/settings', ['vicidial' => ['agentcall_manual' => '0', 'vicidial_transfers' => '0',
            'hotkeys_active' => '1', 'wrapup_seconds_override' => '20', 'manual_dial_filter' => 'CAMPLISTS_ONLY']])->assertOk();

        $this->asMember($worker);
        $base = '/api/v1/organizations/'.$org->id.'/softphone';
        $settings = $this->getJson($base.'/campaign-settings')->assertOk()->json('data.settings');
        $this->assertSame(['20', 'N', 'N', 'Y', 'Y', 'CAMPLISTS_ONLY'], [$settings['wrapup_seconds'], $settings['manual_dial_allowed'], $settings['transfers_allowed'],
            $settings['hotkeys_active'], $settings['recording_allowed'], $settings['manual_dial_filter']]);
        $this->postJson($base.'/dial', ['destination' => '3055550101'])->assertForbidden();
        $settingsService = app(\App\Modules\Campaigns\CampaignSettings::class);
        $this->assertFalse($settingsService->allows($worker, $org->id, 'transfers'));
        $this->assertTrue($settingsService->allows($worker, $org->id, 'recording'));
        $this->assertTrue($settingsService->allows($super, $org->id, 'manual_dial'), 'a Super Admin is never limited');
        $this->assertNotNull(app(\App\Modules\Campaigns\CampaignSettings::class)->manualDialRefusal($worker, $org->id, '3055550101'), 'CAMPLISTS without a campaign refuses');
    }
}
