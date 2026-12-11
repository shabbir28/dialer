<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Campaigns\CampaignAccess;
use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class GroupVicidialTest extends WorkspaceTestCase
{
    private int $org;
    private User $admin;

    private function team(string $name = 'Closers'): int
    {
        $branch = DB::table('organization_branches')->where('organization_id', $this->org)->value('id')
            ?? DB::table('organization_branches')->insertGetId(['organization_id' => $this->org, 'name' => 'Main']);

        return DB::table('organization_teams')->insertGetId(['organization_id' => $this->org, 'branch_id' => $branch, 'name' => $name]);
    }

    private function boot(): void
    {
        [$this->admin, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($this->admin);
    }

    private function url(int $team): string
    {
        return '/api/v1/organizations/'.$this->org.'/teams/'.$team.'/vicidial';
    }

    /** An agent in the team, assigned to the given campaigns. */
    private function agent(int $team, array $campaigns): User
    {
        $id = $this->postJson('/api/v1/identity/users', ['name' => 'Group agent', 'email' => 'ga.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678',
            'role' => 'agent', 'organization_id' => $this->org])->assertCreated()->json('data.id');
        DB::table('organization_memberships')->where('organization_id', $this->org)->where('user_id', $id)->update(['team_id' => $team]);
        $this->putJson('/api/v1/organizations/'.$this->org.'/campaign-assignments/'.$id, ['campaign_ids' => $campaigns])->assertOk();

        return User::find($id);
    }

    private function campaign(string $code): int
    {
        return $this->postJson('/api/v1/organizations/'.$this->org.'/campaigns', ['code' => Str::upper($code).Str::upper(Str::random(4)), 'name' => $code, 'kind' => 'outreach'])->assertCreated()->json('data.id');
    }

    public function test_the_settings_are_read_saved_and_validated(): void
    {
        $this->boot();
        $team = $this->team();
        $campaign = $this->campaign('Main');
        $view = $this->getJson($this->url($team))->assertOk()->json('data');
        $this->assertSame(0, $view['version']);
        $this->assertSame('N', $view['settings']['agent_call_log_view']);
        $this->assertSame('Y', $view['settings']['agent_xfer_blind_transfer']);
        $this->assertSame([], $view['lists']['campaigns']);
        $this->assertArrayHasKey('agent-time', $view['reports']);

        $this->putJson($this->url($team), ['expected_version' => 0, 'settings' => ['agent_call_log_view' => 'Y'],
            'lists' => ['campaigns' => [$campaign], 'allowed_reports' => ['agent-time']]])->assertOk()->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.lists.campaigns.0', (string) $campaign)->assertJsonPath('data.settings.agent_call_log_view', 'Y');
        $this->putJson($this->url($team), ['expected_version' => 0, 'settings' => []])->assertStatus(409);
        $this->putJson($this->url($team), ['expected_version' => 1, 'settings' => ['agent_call_log_view' => 'maybe']])->assertStatus(422);
        $this->putJson($this->url($team), ['expected_version' => 1, 'lists' => ['allowed_reports' => ['nope']]])->assertStatus(422);
        $this->putJson($this->url($team), ['expected_version' => 1, 'lists' => ['campaigns' => [99999999]]])->assertStatus(422);
        $this->getJson($this->url(99999999))->assertNotFound();
    }

    public function test_allowed_campaigns_narrow_the_campaigns_of_the_groups_agents(): void
    {
        $this->boot();
        $team = $this->team();
        $a = $this->campaign('Alpha');
        $b = $this->campaign('Beta');
        $agent = $this->agent($team, [$a, $b]);
        $access = app(CampaignAccess::class);
        $this->assertEqualsCanonicalizing([$a, $b], $access->ids($agent, $this->org));

        $this->putJson($this->url($team), ['expected_version' => 0, 'lists' => ['campaigns' => [$a]]])->assertOk();
        $this->assertSame([$a], $access->ids($agent, $this->org));
        $this->putJson($this->url($team), ['expected_version' => 1, 'lists' => ['campaigns' => []]])->assertOk();
        $this->assertEqualsCanonicalizing([$a, $b], $access->ids($agent, $this->org), 'an empty list means all campaigns');
    }

    public function test_allowed_reports_limit_the_reports_a_member_can_run(): void
    {
        $this->boot();
        $team = $this->team();
        DB::table('organization_memberships')->where('organization_id', $this->org)->where('user_id', $this->admin->id)->update(['team_id' => $team]);
        $today = now()->toDateString();
        $run = fn (string $report) => $this->postJson('/api/v1/organizations/'.$this->org.'/reports/vicidial/'.$report, ['from' => $today, 'to' => $today, 'timezone' => 'UTC']);
        $menu = fn () => $this->getJson('/api/v1/organizations/'.$this->org.'/reports/vicidial')->assertOk()->json('data.allowed');

        $run('export-calls')->assertOk();
        $this->assertNull($menu());
        $this->putJson($this->url($team), ['expected_version' => 0, 'lists' => ['allowed_reports' => ['agent-time']]])->assertOk();
        $run('export-calls')->assertForbidden();
        $run('agent-time')->assertOk();
        $this->assertSame(['agent-time'], $menu());
    }

    public function test_the_group_decides_call_log_view_and_transfers_for_its_agents(): void
    {
        $this->boot();
        $team = $this->team();
        $agent = $this->agent($team, []);
        $policy = app(\App\Modules\Agents\AgentDialerPolicy::class);
        $this->assertContains('call_history', $policy->state($this->org, $agent)['permissions'], 'a group never saved on this screen changes nothing');

        $this->putJson($this->url($team), ['expected_version' => 0, 'settings' => ['agent_call_log_view' => 'N']])->assertOk();
        $this->assertNotContains('call_history', $policy->state($this->org, $agent)['permissions']);
        $this->assertContains('transfer', $policy->state($this->org, $agent)['permissions']);
        $off = ['agent_xfer_consultative' => 'N', 'agent_xfer_dial_override' => 'N', 'agent_xfer_vm_transfer' => 'N', 'agent_xfer_blind_transfer' => 'N',
            'agent_xfer_dial_with_customer' => 'N', 'agent_xfer_park_customer_dial' => 'N', 'agent_call_log_view' => 'Y'];
        $this->putJson($this->url($team), ['expected_version' => 1, 'settings' => $off])->assertOk();
        $state = $policy->state($this->org, $agent)['permissions'];
        $this->assertNotContains('transfer', $state);
        $this->assertContains('call_history', $state);
    }

    public function test_the_group_ip_whitelists_use_the_ip_lists_of_the_admin_screens(): void
    {
        $this->boot();
        $team = $this->team();
        $agent = $this->agent($team, []);
        $settings = '/api/v1/organizations/'.$this->org.'/softphone/campaign-settings';
        $from = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip]);
        $setGroup = function (array $values) use ($team): void {
            $this->asMember($this->admin);
            $version = (int) $this->getJson($this->url($team))->json('data.version');
            $this->putJson($this->url($team), ['expected_version' => $version, 'settings' => $values])->assertOk();
        };
        $this->asMember($agent);
        $from('10.9.9.9')->getJson($settings)->assertOk();

        $this->asMember($this->admin);
        $this->postJson('/api/v1/organizations/'.$this->org.'/admin/ip-lists', ['code' => 'OFFICE', 'settings' => ['ip_list_name' => 'Office', 'active' => 'Y', 'ip_address' => "10.1.2.0/24 # office\n192.168.5.*\n203.0.113.7"]])->assertCreated();
        $setGroup(['agent_ip_list' => 'OFFICE']);
        $this->asMember($agent);
        foreach (['10.1.2.77', '192.168.5.40', '203.0.113.7'] as $ip) {
            $from($ip)->getJson($settings)->assertOk();
        }
        foreach (['10.1.3.1', '203.0.113.8', '8.8.8.8'] as $ip) {
            $from($ip)->getJson($settings)->assertForbidden();
        }
        $this->asMember($this->admin);
        $from('8.8.8.8')->getJson($settings)->assertOk();   // a Super Admin is never locked out

        $setGroup(['agent_ip_list' => 'MISSING']);
        $this->asMember($agent);
        $from('10.1.2.77')->getJson($settings)->assertForbidden();   // a list that does not exist refuses everyone

        $this->asMember($this->admin);
        $this->putJson('/api/v1/organizations/'.$this->org.'/admin/ip-lists/OFFICE', ['expected_revision' => 1, 'settings' => ['active' => 'N']])->assertOk();
        $setGroup(['agent_ip_list' => 'OFFICE']);
        $this->asMember($agent);
        $from('8.8.8.8')->getJson($settings)->assertOk();   // an inactive list is off
        $this->asMember($this->admin);
        $setGroup(['agent_ip_list' => '--- DISABLED ---']);
    }

    public function test_shift_enforcement_keeps_a_group_to_its_shifts(): void
    {
        $this->boot();
        $team = $this->team();
        $agent = $this->agent($team, []);
        $settings = '/api/v1/organizations/'.$this->org.'/softphone/campaign-settings';
        $this->postJson('/api/v1/organizations/'.$this->org.'/admin/shifts', ['code' => 'DAY', 'settings' => ['shift_name' => 'Weekday office', 'shift_start_time' => '0900', 'shift_length' => '08:00', 'shift_weekdays' => '1 2 3 4 5']])->assertCreated();
        $this->postJson('/api/v1/organizations/'.$this->org.'/admin/shifts', ['code' => 'NIGHT', 'settings' => ['shift_name' => 'Night', 'shift_start_time' => '2200', 'shift_length' => '06:00', 'shift_weekdays' => '1']])->assertCreated();
        $this->putJson($this->url($team), ['expected_version' => 0, 'settings' => ['shift_enforcement' => 'ALL'], 'lists' => ['shifts' => ['NOPE']]])->assertStatus(422);
        $this->putJson($this->url($team), ['expected_version' => 0, 'settings' => ['shift_enforcement' => 'ALL'], 'lists' => ['shifts' => ['DAY', 'NIGHT']]])->assertOk()->assertJsonPath('data.lists.shifts.1', 'NIGHT');
        $at = function (string $when, int $status) use ($agent, $settings): void {
            \Illuminate\Support\Carbon::setTestNow($when);
            try {
                $this->asMember($agent);
                $this->getJson($settings)->assertStatus($status);
            } finally {
                \Illuminate\Support\Carbon::setTestNow();
            }
        };
        $at('2026-12-14 10:00:00 UTC', 200);   // Monday in the day shift
        $at('2026-12-14 20:00:00 UTC', 403);   // Monday evening: between the shifts
        $at('2026-12-14 23:00:00 UTC', 200);   // Monday in the night shift
        $at('2026-12-15 03:00:00 UTC', 200);   // Tuesday after midnight: the Monday night shift is still running
        $at('2026-12-15 05:00:00 UTC', 403);   // it ended at 04:00
        $at('2026-12-19 10:00:00 UTC', 403);   // Saturday
        $this->asMember($this->admin);
        $this->putJson($this->url($team), ['expected_version' => 1, 'settings' => ['shift_enforcement' => 'OFF']])->assertOk();
        $at('2026-12-19 10:00:00 UTC', 200);   // enforcement off
        $this->asMember($this->admin);
        $this->putJson($this->url($team), ['expected_version' => 2, 'settings' => ['shift_enforcement' => 'START']])->assertOk();
        $at('2026-12-19 10:00:00 UTC', 403);   // START: the softphone cannot be opened outside the shift
    }

    public function test_timeclock_records_hours_and_forced_login_gates_the_softphone(): void
    {
        $this->boot();
        $team = $this->team();
        $agent = $this->agent($team, []);
        $clock = '/api/v1/organizations/'.$this->org.'/timeclock';
        $settings = '/api/v1/organizations/'.$this->org.'/softphone/campaign-settings';
        $this->putJson($this->url($team), ['expected_version' => 0, 'settings' => ['forced_timeclock_login' => 'Y']])->assertOk();
        $this->asMember($agent);
        $this->getJson($settings)->assertForbidden();          // not clocked in
        \Illuminate\Support\Carbon::setTestNow('2026-12-14 09:00:00 UTC');
        try {
            $this->asMember($agent);
            $this->postJson($clock, ['action' => 'out'])->assertStatus(409);
            $this->postJson($clock, ['action' => 'in'])->assertOk()->assertJsonPath('data.status', 'in');
            $this->postJson($clock, ['action' => 'in'])->assertStatus(409);
            $this->getJson($settings)->assertOk();
            \Illuminate\Support\Carbon::setTestNow('2026-12-14 11:30:00 UTC');
            $this->asMember($agent);
            $this->postJson($clock, ['action' => 'out'])->assertOk()->assertJsonPath('data.status', 'out');
            $this->getJson($clock.'/report?view=users&from=2026-12-14&to=2026-12-14')->assertForbidden();   // reports need the agents permission
            $this->asMember($this->admin);
            $this->getJson($clock.'/report?view=users&from=2026-12-14&to=2026-12-14')->assertOk()
                ->assertJsonPath('data.rows.0.seconds', 9000)->assertJsonPath('data.rows.0.clock_ins', 1);
            $this->getJson($clock.'/report?view=status&from=2026-12-14&to=2026-12-14')->assertOk();
            $this->getJson($clock.'/report?view=detail&user_id='.$agent->id.'&from=2026-12-14&to=2026-12-14')->assertOk()->assertJsonCount(2, 'data.events');
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
        $this->asMember($agent);
        $this->getJson($settings)->assertForbidden();          // clocked out again
    }

    public function test_reports_can_be_run_per_user_group_and_by_group(): void
    {
        $this->boot();
        $a = $this->team('Alpha');
        $b = $this->team('Beta');
        $one = $this->agent($a, []);
        $two = $this->agent($b, []);
        $at = now()->subMinutes(10);
        foreach ([[$one, 60], [$one, 30], [$two, 10]] as [$user, $seconds]) {
            DB::table('softphone_calls')->insert(['organization_id' => $this->org, 'user_id' => $user->id, 'client_ref' => (string) Str::uuid(), 'direction' => 'outbound', 'number' => '+1555010'.random_int(1000, 9999),
                'outcome' => 'completed', 'duration_seconds' => $seconds, 'disposition' => 'A', 'started_at' => $at, 'created_at' => $at]);
        }
        $today = now()->toDateString();
        $run = fn (string $report, array $extra = []) => $this->postJson('/api/v1/organizations/'.$this->org.'/reports/vicidial/'.$report, ['from' => $today, 'to' => $today, 'timezone' => 'UTC'] + $extra);

        $teams = collect($run('team-performance')->assertOk()->json('data.sections.0.rows'))->keyBy('group');
        $this->assertSame(2, $teams['Alpha']['calls']);
        $this->assertSame('0:01:30', $teams['Alpha']['talk']);
        $this->assertSame(1, $teams['Beta']['calls']);
        $this->assertSame(1, $run('agent-performance', ['team_ids' => [$b]])->json('data.sections.0.totals.calls'));
        $hourly = $run('user-group-hourly')->assertOk()->json('data.sections.0');
        $this->assertSame(3, $hourly['totals']['total']);
        $this->assertContains('Alpha', array_column($hourly['columns'], 'label'));
    }

    public function test_allowed_user_groups_narrow_the_users_and_reports_an_admin_sees(): void
    {
        $this->boot();
        $mine = $this->team('Mine');
        $other = $this->team('Other');
        $inMine = $this->agent($mine, []);
        $inOther = $this->agent($other, []);
        [$lead] = $this->member('owner', 'operator');
        DB::table('organization_memberships')->insert(['organization_id' => $this->org, 'user_id' => $lead->id, 'role' => 'manager', 'team_id' => $mine]);
        foreach ([$inMine, $inOther] as $agent) {
            DB::table('campaign_assignments')->insertOrIgnore(['organization_id' => $this->org, 'user_id' => $agent->id, 'campaign_id' => $c = $this->campaign('Shared'), 'created_at' => now()]);
            DB::table('campaign_assignments')->insertOrIgnore(['organization_id' => $this->org, 'user_id' => $lead->id, 'campaign_id' => $c, 'created_at' => now()]);
        }
        $visible = fn () => User::query()->visibleInIdentityDirectory($lead)->pluck('users.id')->all();
        $this->assertContains($inOther->id, $visible());
        $this->putJson($this->url($mine), ['expected_version' => 0, 'lists' => ['admin_viewable_groups' => [$mine]]])->assertOk();
        $this->assertContains($inMine->id, $visible());
        $this->assertNotContains($inOther->id, $visible());
    }

    public function test_a_viewer_cannot_change_a_group_and_another_workspace_is_missing(): void
    {
        $this->boot();
        $team = $this->team();
        [$other, $otherOrg] = $this->member();
        $foreign = DB::table('organization_branches')->insertGetId(['organization_id' => $otherOrg->id, 'name' => 'B']);
        $foreignTeam = DB::table('organization_teams')->insertGetId(['organization_id' => $otherOrg->id, 'branch_id' => $foreign, 'name' => 'Foreign']);
        $this->getJson('/api/v1/organizations/'.$this->org.'/teams/'.$foreignTeam.'/vicidial')->assertNotFound();

        [$agent] = $this->member('owner', 'agent');
        DB::table('organization_memberships')->insert(['organization_id' => $this->org, 'user_id' => $agent->id, 'role' => 'manager']);
        $this->asMember($agent);
        $this->putJson($this->url($team), ['expected_version' => 0, 'settings' => []])->assertForbidden();
    }
}
