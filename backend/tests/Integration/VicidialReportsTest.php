<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class VicidialReportsTest extends WorkspaceTestCase
{
    private function seedCalls(int $org, int $user, array $rows): void
    {
        foreach ($rows as [$direction, $status, $seconds, $at]) {
            DB::table('softphone_calls')->insert(['organization_id' => $org, 'user_id' => $user, 'client_ref' => (string) Str::uuid(), 'direction' => $direction,
                'number' => '+1555010'.random_int(1000, 9999), 'outcome' => $seconds > 0 ? 'completed' : 'cancelled', 'duration_seconds' => $seconds, 'disposition' => $status,
                'started_at' => $at, 'created_at' => $at]);
        }
    }

    private function report(int $org, string $report, array $body = []): \Illuminate\Testing\TestResponse
    {
        $today = now()->toDateString();

        return $this->postJson('/api/v1/organizations/'.$org.'/reports/vicidial/'.$report, $body + ['from' => $today, 'to' => $today, 'timezone' => 'UTC']);
    }

    public function test_reports_are_computed_from_the_workspace_calls(): void
    {
        [$admin, $organization] = $this->member();
        $this->asMember($admin);
        $org = $organization->id;
        [$other, $otherOrg] = $this->member();
        $at = now()->subMinutes(30);
        $this->seedCalls($org, $admin->id, [['outbound', 'SALE', 120, $at], ['outbound', 'NA', 0, $at], ['outbound', 'SALE', 60, $at], ['inbound', 'A', 30, $at]]);
        $this->seedCalls($otherOrg->id, $other->id, [['outbound', 'SALE', 999, $at]]);

        $out = $this->report($org, 'outbound-calling')->assertOk()->json('data');
        $this->assertSame('Outbound Calling Report', $out['title']);
        $totals = collect($out['sections'][0]['rows'])->pluck('value', 'metric');
        $this->assertSame(3, $totals['Total calls']);
        $statuses = collect($out['sections'][1]['rows'])->keyBy('status');
        $this->assertSame(2, $statuses['SALE']['calls']);
        $this->assertSame('0:03:00', $statuses['SALE']['talk']);
        $this->assertSame(3, $out['sections'][1]['totals']['calls']);

        $this->assertSame(1, $this->report($org, 'inbound-calling')->assertOk()->json('data.sections.1.totals.calls'));

        $perf = $this->report($org, 'agent-performance')->assertOk()->json('data.sections.0');
        $this->assertCount(1, $perf['rows']);
        $this->assertSame(4, $perf['rows'][0]['calls']);
        $this->assertSame(3, $perf['rows'][0]['answered']);
        $this->assertSame('0:03:30', $perf['totals']['talk']);

        $detail = $this->report($org, 'agent-status')->assertOk()->json('data.sections.0');
        $this->assertSame(2, $detail['rows'][0]['s_SALE']);

        $this->assertCount(4, $this->report($org, 'export-calls')->assertOk()->json('data.sections.0.rows'));
        $this->assertSame(1, count($this->report($org, 'agent-daily')->assertOk()->json('data.sections')));
        $this->report($org, 'agent-time')->assertOk();
        $this->report($org, 'user-login')->assertOk();
        $this->report($org, 'lists-overview')->assertOk();
    }

    public function test_the_lead_interval_and_comparison_reports(): void
    {
        [$admin, $organization] = $this->member();
        $this->asMember($admin);
        $org = $organization->id;
        $list = DB::table('lead_lists')->insertGetId(['organization_id' => $org, 'name' => 'Main', 'fields' => '[]']);
        foreach ([['2145550001', 'WEB1', 'V1'], ['2145550002', 'WEB1', 'V2'], ['2145550003', '', '']] as [$phone, $source, $vendor]) {
            DB::table('lead_records')->insert(['organization_id' => $org, 'list_id' => $list, 'subject_ref' => 'sub_'.Str::lower(Str::random(10)),
                'attributes' => json_encode(['phone_number' => $phone, 'source_id' => $source, 'vendor_lead_code' => $vendor]), 'provenance' => 'lab']);
        }
        $at = now()->subMinutes(20);
        foreach ([['12145550001', 'SALE', 60], ['12145550001', 'NA', 0], ['12145550002', 'NA', 0]] as [$number, $status, $seconds]) {
            DB::table('softphone_calls')->insert(['organization_id' => $org, 'user_id' => $admin->id, 'client_ref' => (string) Str::uuid(), 'direction' => 'outbound', 'number' => $number,
                'outcome' => $seconds > 0 ? 'completed' : 'cancelled', 'duration_seconds' => $seconds, 'disposition' => $status, 'started_at' => $at, 'created_at' => $at]);
        }
        $statuses = $this->report($org, 'list-statuses')->assertOk()->json('data.sections.0');
        $this->assertSame(3, $statuses['totals']['leads']);
        $this->assertSame(2, $statuses['totals']['s_NA']);   // the latest call of leads 1 and 2 was NA
        $this->assertSame(1, $statuses['totals']['s_NEW']);
        $counts = $this->report($org, 'called-counts')->assertOk()->json('data.sections.0.totals');
        $this->assertSame(1, $counts['c0']);
        $this->assertSame(1, $counts['c1']);
        $this->assertSame(1, $counts['c2']);
        $sources = $this->report($org, 'lead-source')->assertOk()->json('data.sections.0.rows');
        $this->assertSame('WEB1', $sources[1]['group']);
        $this->assertSame(2, $sources[1]['leads']);
        $this->report($org, 'campaign-statuses')->assertOk();
        $this->assertSame(3, $this->report($org, 'outbound-interval')->assertOk()->json('data.sections.0.totals.calls'));
        $this->assertSame(24, count($this->report($org, 'inbound-hourly')->assertOk()->json('data.sections.0.rows')));
        $this->assertSame(1, count($this->report($org, 'performance-comparison')->assertOk()->json('data.sections.0.rows')));
        $this->report($org, 'agent-days-time')->assertOk();
        $this->report($org, 'time-sheet')->assertOk();
    }

    public function test_the_agent_filter_narrows_every_report(): void
    {
        [$admin, $organization] = $this->member();
        $this->asMember($admin);
        $org = $organization->id;
        $second = $this->postJson('/api/v1/identity/users', ['name' => 'Second', 'email' => 'second.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678',
            'role' => 'agent', 'organization_id' => $org])->assertCreated()->json('data.id');
        $at = now()->subMinutes(10);
        $this->seedCalls($org, $admin->id, [['outbound', 'A', 10, $at]]);
        $this->seedCalls($org, $second, [['outbound', 'A', 20, $at], ['outbound', 'B', 0, $at]]);

        $this->assertSame(2, $this->report($org, 'agent-performance', ['user_ids' => [$second]])->json('data.sections.0.totals.calls') - 0);
        $this->assertCount(2, $this->report($org, 'export-calls', ['user_ids' => [$second]])->json('data.sections.0.rows'));
    }

    public function test_a_campaign_filter_includes_the_people_of_its_user_groups_and_a_group_filter_only_its_own(): void
    {
        [$admin, $organization] = $this->member();
        $this->asMember($admin);
        $org = $organization->id;
        $make = fn (string $name): int => (int) $this->postJson('/api/v1/identity/users', ['name' => $name, 'email' => Str::lower($name).'.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Agent-12345678', 'role' => 'agent', 'organization_id' => $org])->assertCreated()->json('data.id');
        $inGroup = $make('Ingroup');
        $otherGroup = $make('Othergroup');
        $outside = $make('Outside');
        $campaign = DB::table('campaigns')->insertGetId(['organization_id' => $org, 'code' => 'RC', 'name' => 'Report campaign', 'kind' => 'service', 'provider_key' => 'rc', 'current_version' => 0]);
        $groupA = DB::table('campaigns')->insertGetId(['organization_id' => $org, 'parent_id' => $campaign, 'code' => 'RCA', 'name' => 'Group A', 'kind' => 'service', 'provider_key' => 'rca', 'current_version' => 0]);
        $groupB = DB::table('campaigns')->insertGetId(['organization_id' => $org, 'parent_id' => $campaign, 'code' => 'RCB', 'name' => 'Group B', 'kind' => 'service', 'provider_key' => 'rcb', 'current_version' => 0]);
        foreach ([[$inGroup, $groupA], [$otherGroup, $groupB]] as [$user, $assigned]) {
            DB::table('campaign_assignments')->insert(['organization_id' => $org, 'user_id' => $user, 'campaign_id' => $assigned, 'created_at' => now()]);
        }
        $at = now()->subMinutes(10);
        foreach ([$inGroup, $otherGroup, $outside] as $user) {
            $this->seedCalls($org, $user, [['outbound', 'A', 10, $at]]);
        }

        $count = fn (array $filter): int => count($this->report($org, 'export-calls', $filter)->assertOk()->json('data.sections.0.rows'));
        self::assertSame(2, $count(['campaign_ids' => [$campaign]]));
        self::assertSame(1, $count(['campaign_ids' => [$groupA]]));
        self::assertSame(1, $count(['campaign_ids' => [$groupB]]));
    }

    public function test_the_window_and_the_report_name_are_validated(): void
    {
        [$admin, $organization] = $this->member();
        $this->asMember($admin);
        $this->report($organization->id, 'nonsense')->assertNotFound();
        $this->report($organization->id, 'export-calls', ['from' => '2026-01-01', 'to' => '2026-03-01'])->assertStatus(422);
        $this->report($organization->id, 'export-calls', ['user_ids' => ['x']])->assertStatus(422);
    }

    public function test_a_member_without_the_reports_permission_is_refused(): void
    {
        [$admin, $organization] = $this->member();
        [$agent] = $this->member('owner', 'agent');
        DB::table('organization_memberships')->insert(['organization_id' => $organization->id, 'user_id' => $agent->id, 'role' => 'manager']);
        $this->asMember($agent);
        $this->report($organization->id, 'export-calls')->assertForbidden();
    }

    public function test_the_inbound_reports_count_answered_and_missed_calls_and_describe_the_setup(): void
    {
        [$admin, $organization] = $this->member();
        $this->asMember($admin);
        $org = $organization->id;
        $at = now()->subMinutes(30);
        $this->seedCalls($org, $admin->id, [['inbound', 'A', 60, $at], ['inbound', 'A', 0, $at], ['inbound', 'A', 30, $at], ['outbound', 'SALE', 99, $at]]);

        $daily = $this->report($org, 'inbound-daily')->assertOk()->json('data');
        $this->assertSame('Inbound Daily Report', $daily['title']);
        $this->assertSame(3, $daily['sections'][0]['totals']['calls']);
        $this->assertSame(2, $daily['sections'][0]['totals']['answered']);
        $this->assertSame(1, $daily['sections'][0]['totals']['missed']);
        $this->assertSame(66.7, $daily['sections'][0]['totals']['answer_rate']);
        $this->assertStringContainsString('DID or in-group', implode(' ', $daily['notes']));

        $agents = $this->report($org, 'inbound-agents')->assertOk()->json('data.sections.0');
        $this->assertSame(3, $agents['rows'][0]['calls']);
        $this->assertSame('0:01:30', $agents['rows'][0]['talk']);

        $callers = $this->report($org, 'inbound-callers')->assertOk()->json('data.sections.0.rows');
        $this->assertSame(3, array_sum(array_column($callers, 'calls')));

        DB::table('inbound_groups')->insert(['organization_id' => $org, 'code' => 'SALES', 'name' => 'Sales', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('inbound_destinations')->insert(['organization_id' => $org, 'name' => 'Main', 'code' => 'did_15551234567', 'kind' => 'did']);
        $setup = $this->report($org, 'inbound-setup')->assertOk()->json('data.sections');
        $this->assertSame('SALES', $setup[0]['rows'][0]['code']);
        $this->assertSame('+15551234567', $setup[1]['rows'][0]['did']);
        $this->assertCount(3, $setup);
        $this->assertStringNotContainsString('DID or in-group', implode(' ', $this->report($org, 'inbound-setup')->json('data.notes')));
    }

    public function test_agent_and_interval_reports_count_softphone_calls_in_scope(): void
    {
        [$owner, $org] = $this->member();
        [$outsider, $other] = $this->member();
        $this->travelTo(Carbon::parse('2026-12-05T00:00:00Z'));
        $this->asMember($owner);
        $url = '/api/v1/organizations/'.$org->id.'/reports/operations';
        $range = ['from' => '2026-12-04', 'to' => '2026-12-04', 'timezone' => 'Asia/Karachi'];
        $add = fn (int $tenant, int $user, string $direction, string $outcome, int $seconds, string $at, ?string $disposition) => DB::table('softphone_calls')->insert([
            'organization_id' => $tenant, 'user_id' => $user, 'client_ref' => (string) Str::uuid(), 'direction' => $direction,
            'number' => '+15550100', 'outcome' => $outcome, 'duration_seconds' => $seconds, 'disposition' => $disposition,
            'started_at' => $at, 'created_at' => $at,
        ]);
        $add($org->id, $owner->id, 'outbound', 'completed', 60, '2026-12-04T18:58:00Z', 'SALE');
        $add($org->id, $owner->id, 'outbound', 'no_answer', 0, '2026-12-04T18:50:00Z', 'NA');
        $add($org->id, $owner->id, 'inbound', 'completed', 30, '2026-12-04T10:00:00Z', 'SALE');
        $add($org->id, $owner->id, 'outbound', 'completed', 99, '2026-12-04T19:00:00Z', 'SALE'); // next local day
        $add($other->id, $outsider->id, 'outbound', 'completed', 500, '2026-12-04T18:58:00Z', 'FOREIGN');

        $agents = $this->postJson($url, $range + ['report' => 'agent-calls'])->assertOk();
        $agents->assertJsonPath('data.total', 1)->assertJsonPath('data.rows.0.2', 3)->assertJsonPath('data.rows.0.3', 1)
            ->assertJsonPath('data.rows.0.4', 2)->assertJsonPath('data.rows.0.5', 2)->assertJsonPath('data.rows.0.7', 90)
            ->assertJsonPath('data.rows.0.9', 66.7);
        self::assertStringNotContainsString('FOREIGN', $agents->getContent());

        $this->postJson($url, $range + ['report' => 'agent-calls', 'filter' => ['direction' => 'inbound']])
            ->assertOk()->assertJsonPath('data.rows.0.2', 1);

        $hours = $this->postJson($url, $range + ['report' => 'calls-by-hour'])->assertOk()->assertJsonPath('data.total', 2);
        self::assertSame([15, 23], array_column($hours->json('data.rows'), 0));
        $days = $this->postJson($url, $range + ['report' => 'calls-by-day'])->assertOk()->assertJsonPath('data.total', 1);
        self::assertSame('2026-12-04', $days->json('data.rows.0.0'));

        $dispositions = $this->postJson($url, $range + ['report' => 'agent-dispositions'])->assertOk();
        self::assertSame([['SALE', 2, 66.7], ['NA', 1, 33.3]], $dispositions->json('data.rows'));

        $this->asMember($outsider);
        $this->postJson($url, $range + ['report' => 'agent-calls'])->assertNotFound();
    }

    public function test_system_summary_and_server_health_report_only_measured_values(): void
    {
        [$owner, $org] = $this->member();
        $this->asMember($owner);
        $url = '/api/v1/organizations/'.$org->id.'/reports/operations';
        $range = ['from' => '2026-12-04', 'to' => '2026-12-04', 'timezone' => 'UTC'];

        $summary = $this->postJson($url, $range + ['report' => 'system-summary'])->assertOk();
        $items = array_column($summary->json('data.rows'), 1, 0);
        self::assertArrayHasKey('Active users', $items);
        self::assertSame('0', $items['Active calls (observed)']);
        self::assertSame('0', $items['Softphone calls today']);

        $health = $this->postJson($url, $range + ['report' => 'server-health'])->assertOk();
        $items = array_column($health->json('data.rows'), 1, 0);
        self::assertSame('Connected', $items['Database connection']);
        self::assertSame('Not collected', $items['CPU, memory, disk and load']);
        self::assertSame('Not collected', $items['Redis connectivity']);
    }
}
