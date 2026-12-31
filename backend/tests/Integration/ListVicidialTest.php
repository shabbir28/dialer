<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ListVicidialTest extends WorkspaceTestCase
{
    private int $org;
    private int $admin;

    private function boot(): int
    {
        [$user, $organization] = $this->member();
        $this->org = $organization->id;
        $this->admin = $user->id;
        $this->asMember($user);

        return DB::table('lead_lists')->insertGetId(['organization_id' => $this->org, 'name' => 'List '.Str::random(4), 'fields' => '[]']);
    }

    private function lead(int $list, string $phone, array $more = []): void
    {
        DB::table('lead_records')->insert(['organization_id' => $this->org, 'list_id' => $list, 'subject_ref' => 'sub_'.Str::lower(Str::random(8)),
            'attributes' => json_encode(['phone_number' => $phone] + $more), 'provenance' => 'lab']);
    }

    private function dialed(string $phone, string $status, $at = null): void
    {
        $at ??= now()->subMinutes(5);
        DB::table('softphone_calls')->insert(['organization_id' => $this->org, 'user_id' => $this->admin, 'client_ref' => (string) Str::uuid(), 'direction' => 'outbound',
            'number' => $phone, 'outcome' => 'completed', 'duration_seconds' => 10, 'disposition' => $status, 'started_at' => $at, 'created_at' => $at]);
    }

    /** The lead's dial state, as the dialer and the agents' dispositions keep it: its status, how often it was called and when last. */
    private function state(string $phone, string $status, int $calls, $at = null): void
    {
        DB::table('lead_records')->where('organization_id', $this->org)->whereRaw("attributes->>'phone_number' = ?", [$phone])
            ->update(['dial_status' => $status, 'called_count' => $calls, 'last_called_at' => $at ?? now()->subMinutes(5)]);
    }

    private function url(int $list, string $tail = ''): string
    {
        return '/api/v1/organizations/'.$this->org.'/lead-lists/'.$list.'/vicidial'.$tail;
    }

    public function test_the_statistics_tables_follow_the_calls_made_to_the_leads(): void
    {
        $list = $this->boot();
        $this->lead($list, '+15550101001', ['owner' => 'alice', 'rank' => '5']);
        $this->lead($list, '+15550101002', ['state' => 'CA']);
        $this->lead($list, '+15550101003', ['state' => 'TX']);
        $this->state('+15550101001', 'SALE', 2);
        $this->state('+15550101002', 'NI', 1);

        $stats = $this->getJson($this->url($list, '/stats'))->assertOk()->json('data');
        $this->assertSame(3, $stats['total']);
        $rows = collect($stats['statuses'])->keyBy('status');
        $this->assertSame(1, $rows['NEW']['not_called']);
        $this->assertSame(1, $rows['NEW']['dialable']);
        $this->assertSame(1, $rows['NI']['called']);
        $this->assertSame(1, $rows['SALE']['called']);
        $this->assertSame(100.0, (float) $rows['SALE']['penetration']);
        $this->assertSame(2, $stats['called_counts']['max']);
        $this->assertSame([0, 1], collect($stats['called_counts']['rows'])->firstWhere('status', 'SALE')['counts']);
        $this->assertSame(['', 'alice'], array_column($stats['owners'], 'owner'));
        $zones = collect($stats['time_zones'])->keyBy('zone');
        $this->assertSame([1, 0], [$zones['America/Los_Angeles']['called'], $zones['America/Los_Angeles']['not_called']], 'the California lead was called');
        $this->assertSame([0, 1], [$zones['America/Chicago']['called'], $zones['America/Chicago']['not_called']], 'the Texas lead was not');
        $this->assertLessThan((float) $zones['America/Chicago']['gmt'], (float) $zones['America/Los_Angeles']['gmt'], 'Pacific is behind Central');
    }

    public function test_resetting_the_called_status_makes_every_lead_new_again(): void
    {
        $list = $this->boot();
        $this->lead($list, '+15550102001');
        $this->state('+15550102001', 'NI', 1, now()->subHour());

        $this->assertSame(1, collect($this->getJson($this->url($list, '/stats'))->json('data.statuses'))->firstWhere('status', 'NI')['called']);
        $this->postJson($this->url($list, '/reset'))->assertOk()->assertJsonPath('data.version', 1);
        // As on VICIdial the lead keeps its status, but it was not called since the reset.
        $stats = $this->getJson($this->url($list, '/stats'))->json('data');
        $ni = collect($stats['statuses'])->firstWhere('status', 'NI');
        $this->assertSame([0, 1], [$ni['called'], $ni['not_called']]);
        $this->assertSame(0, $stats['called_counts']['max']);
        $this->assertNotNull($stats['reset_at']);
        // A call after the reset counts again.
        $this->state('+15550102001', 'SALE', 2, now()->addMinute());
        $sale = collect($this->getJson($this->url($list, '/stats'))->json('data.statuses'))->firstWhere('status', 'SALE');
        $this->assertSame([1, 0], [$sale['called'], $sale['not_called']]);
    }

    public function test_the_modify_list_settings_are_saved_with_their_version(): void
    {
        $list = $this->boot();
        $view = $this->getJson($this->url($list))->assertOk()->json('data');
        $this->assertSame(0, $view['version']);
        $this->assertSame('campaign', $view['settings']['local_call_time']);
        $this->assertSame('-1', $view['settings']['daily_reset_limit']);

        $this->putJson($this->url($list), ['expected_version' => 0, 'settings' => ['local_call_time' => '9am-5pm', 'web_form_address' => 'https://crm.test/f']])
            ->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.settings.local_call_time', '9am-5pm');
        $this->putJson($this->url($list), ['expected_version' => 0, 'settings' => ['local_call_time' => '24hours']])->assertStatus(409);
        $this->putJson($this->url($list), ['expected_version' => 1, 'settings' => ['local_call_time' => 'whenever']])->assertStatus(422);
        $this->putJson($this->url($list), ['expected_version' => 1, 'settings' => ['unknown' => 'x']])->assertStatus(422);
        $this->assertSame('https://crm.test/f', $this->getJson($this->url($list))->json('data.settings.web_form_address'));
    }

    public function test_scheduled_reset_times_and_the_daily_limit_decide_when_calls_stop_counting(): void
    {
        $now = \Carbon\CarbonImmutable::parse('2026-12-11 15:00:00');
        $cut = fn (array $f): ?string => \App\Modules\Leads\ListVicidial::resetCutoff($f, $now)?->toDateTimeString();
        $this->assertNull($cut([]));
        $this->assertSame('2026-12-11 09:00:00', $cut(['reset_time' => '0900-2100']));
        $this->assertSame('2026-12-11 14:30:00', $cut(['reset_time' => '0900-1430-1800']));
        $this->assertSame('2026-12-11 09:00:00', $cut(['reset_time' => '1430-0900', 'daily_reset_limit' => '1']), 'only the first time of the day counts');
        $this->assertSame('2026-12-11 14:00:00', $cut(['reset_time' => '0900', 'reset_at' => '2026-12-11 14:00:00']), 'a later manual reset wins');
        $this->assertSame('2026-12-11 09:00:00', $cut(['reset_time' => 'bad-0900-2561']));
    }

    public function test_the_list_table_shows_the_call_time_and_the_last_call(): void
    {
        $list = $this->boot();
        $this->lead($list, '+15550103001');
        $this->dialed('+15550103001', 'NI', now()->subHour());
        $this->putJson($this->url($list), ['expected_version' => 0, 'settings' => ['local_call_time' => '9am-9pm']])->assertOk();
        $row = collect($this->getJson('/api/v1/organizations/'.$this->org.'/lead-lists')->assertOk()->json('data'))->firstWhere('id', $list);
        $this->assertSame('9am-9pm', $row['summary']['call_time']);
        $this->assertNotNull($row['summary']['last_call_at']);
    }

    public function test_the_list_table_counts_dialed_leads_from_the_dialer_and_from_hand_calls_once_each(): void
    {
        $list = $this->boot();
        $leads = [];
        foreach (['+15550104001', '+15550104002', '+15550104003', '+15550104004'] as $number) {
            $this->lead($list, $number);
            $leads[] = (int) DB::table('lead_records')->where('list_id', $list)->whereRaw("attributes->>'phone_number' = ?", [$number])->value('id');
        }
        $campaign = DB::table('campaigns')->insertGetId(['organization_id' => $this->org, 'code' => 'DL', 'name' => 'DL', 'kind' => 'outreach', 'current_version' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $attempt = fn (int $lead, string $outcome) => DB::table('auto_dial_attempts')->insert(['organization_id' => $this->org, 'campaign_id' => $campaign,
            'lead_record_id' => $lead, 'number' => '15550104000', 'outcome' => $outcome, 'created_at' => now()->subMinutes(5)]);
        $attempt($leads[0], 'no_answer');
        $attempt($leads[0], 'answered');   // two attempts on one lead still count it once
        $attempt($leads[1], 'refused');    // refused numbers were never dialed
        $this->dialed('+15550104001', 'NI', now()->subHour()); // the same lead called by hand too: still once
        $this->dialed('+15550104003', 'NI', now()->subHour());
        \Illuminate\Support\Facades\Cache::flush();

        $row = collect($this->getJson('/api/v1/organizations/'.$this->org.'/lead-lists')->assertOk()->json('data'))->firstWhere('id', $list);
        $this->assertSame(4, $row['summary']['leads']);
        $this->assertSame(2, $row['summary']['dialed']);
        $this->assertNotNull($row['summary']['last_call_at']);
    }

    public function test_a_list_of_another_workspace_is_missing_and_a_viewer_cannot_change_it(): void
    {
        $list = $this->boot();
        [$other, $otherOrg] = $this->member();
        $foreign = DB::table('lead_lists')->insertGetId(['organization_id' => $otherOrg->id, 'name' => 'Foreign', 'fields' => '[]']);
        $this->getJson($this->url($foreign, '/stats'))->assertNotFound();

        [$agent] = $this->member('owner', 'agent');
        DB::table('organization_memberships')->insert(['organization_id' => $this->org, 'user_id' => $agent->id, 'role' => 'manager']);
        $this->asMember($agent);
        $this->postJson($this->url($list, '/reset'))->assertForbidden();
        $this->putJson($this->url($list), ['expected_version' => 0, 'settings' => []])->assertForbidden();
    }
}
