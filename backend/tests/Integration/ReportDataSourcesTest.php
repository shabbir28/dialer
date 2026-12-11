<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ReportDataSourcesTest extends WorkspaceTestCase
{
    public function test_transfers_call_control_audit_and_schedule_adherence_read_real_rows_only(): void
    {
        [$owner, $org] = $this->member();
        [$outsider, $other] = $this->member();
        $this->travelTo(Carbon::parse('2026-12-05T00:00:00Z'));
        $this->asMember($owner);
        $url = '/api/v1/organizations/'.$org->id.'/reports/operations';
        $range = ['from' => '2026-12-04', 'to' => '2026-12-04', 'timezone' => 'Asia/Karachi'];

        $call = fn (int $tenant, int $user, string $outcome, ?string $to) => DB::table('softphone_calls')->insert([
            'organization_id' => $tenant, 'user_id' => $user, 'client_ref' => (string) Str::uuid(), 'direction' => 'inbound',
            'number' => '+15550100', 'outcome' => $outcome, 'duration_seconds' => 40, 'transferred_to' => $to,
            'started_at' => '2026-12-04T10:00:00Z', 'created_at' => '2026-12-04T10:00:00Z']);
        $call($org->id, $owner->id, 'completed', '+15550111');
        $call($org->id, $owner->id, 'missed', '+15550112');
        $call($org->id, $owner->id, 'completed', null); // not a transfer
        $call($other->id, $outsider->id, 'completed', '+15550113'); // another organization
        $transfers = $this->postJson($url, $range + ['report' => 'transfers'])->assertOk();
        $transfers->assertJsonPath('data.total', 1)->assertJsonPath('data.rows.0.2', 2)->assertJsonPath('data.rows.0.3', 1)
            ->assertJsonPath('data.rows.0.4', 50)->assertJsonPath('data.metrics.0.value', 2);

        $action = fn (int $tenant, string $operation) => DB::table('call_control_actions')->insert([
            'organization_id' => $tenant, 'operation' => $operation, 'mode' => 'simulation', 'parameters' => json_encode(['secret' => 'hidden-value']),
            'created_at' => '2026-12-04T10:00:00Z']);
        $action($org->id, 'hangup');
        $action($other->id, 'foreign-operation');
        $audit = $this->postJson($url, $range + ['report' => 'call-control-audit'])->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.rows.0.2', 'hangup')->assertJsonPath('data.rows.0.5', '(signed-in user)');
        self::assertStringNotContainsString('hidden-value', $audit->getContent());
        self::assertStringNotContainsString('foreign-operation', $audit->getContent());

        $branch = DB::table('organization_branches')->insertGetId(['organization_id' => $org->id, 'name' => 'Main']);
        $team = DB::table('organization_teams')->insertGetId(['organization_id' => $org->id, 'branch_id' => $branch, 'name' => 'Sales']);
        DB::table('organization_memberships')->where('organization_id', $org->id)->where('user_id', $owner->id)->update(['team_id' => $team]);
        $this->postJson($url, $range + ['report' => 'schedule-adherence'])->assertOk()->assertJsonPath('data.total', 0);
        // 2026-12-04 is a Friday (ISO day 5). The shift is 09:00-17:00 for the Sales group.
        DB::table('shifts')->insert(['organization_id' => $org->id, 'name' => 'Day', 'days' => json_encode([5]), 'starts' => '09:00', 'ends' => '17:00',
            'zone' => 'Asia/Karachi', 'team_ids' => json_encode([$team]), 'created_at' => now(), 'updated_at' => now()]);
        foreach ([['2026-12-04T04:00:00Z', '2026-12-04T08:00:00Z'], ['2026-12-04T09:00:00Z', '2026-12-04T10:30:00Z']] as [$in, $out]) {
            DB::table('time_clock_entries')->insert(['organization_id' => $org->id, 'user_id' => $owner->id, 'clocked_in_at' => $in,
                'clocked_out_at' => $out, 'created_at' => $in, 'updated_at' => $in]);
        }
        $this->postJson($url, $range + ['report' => 'schedule-adherence'])->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.rows.0.3', 'Day')->assertJsonPath('data.rows.0.4', 480)->assertJsonPath('data.rows.0.5', 330)
            ->assertJsonPath('data.rows.0.6', 68.8)->assertJsonPath('data.metrics.2.value', '68.8%');
        // A day with no shift scheduled (Saturday) lists nothing.
        $this->postJson($url, ['from' => '2026-12-05', 'to' => '2026-12-05', 'timezone' => 'Asia/Karachi', 'report' => 'schedule-adherence'])
            ->assertOk()->assertJsonPath('data.total', 0);
    }
}
