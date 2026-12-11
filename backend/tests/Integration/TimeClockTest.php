<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class TimeClockTest extends WorkspaceTestCase
{
    public function test_clocking_in_and_out_is_personal_exclusive_and_audited(): void
    {
        [$owner, $org] = $this->member();
        [$outsider, $other] = $this->member();
        $base = '/api/v1/organizations/'.$org->id.'/time-clock';
        $this->asMember($owner);

        $this->getJson($base)->assertOk()->assertJsonPath('data.open', null)->assertJsonPath('data.today_seconds', 0);
        $this->postJson($base.'/clock-out')->assertConflict();
        $this->postJson($base.'/clock-in', ['user_id' => 99])->assertUnprocessable();
        $this->postJson($base.'/clock-in')->assertCreated()->assertJsonPath('data.open.clocked_out_at', null);
        $this->postJson($base.'/clock-in')->assertConflict();
        $this->getJson($base)->assertOk()->assertJsonPath('data.open.clocked_out_at', null);

        $this->postJson($base.'/clock-out')->assertOk()->assertJsonPath('data.open', null);
        $this->postJson($base.'/clock-in')->assertCreated();
        $this->postJson($base.'/clock-out')->assertOk();
        $this->getJson($base.'/entries')->assertOk()->assertJsonPath('meta.total', 2);
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'timeclock.clocked_in']);
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'timeclock.clocked_out']);

        // Another organization's member sees none of it, and cannot use this organization's clock.
        $this->asMember($outsider);
        $this->getJson($base)->assertNotFound();
        $this->getJson('/api/v1/organizations/'.$other->id.'/time-clock/entries')->assertOk()->assertJsonPath('meta.total', 0);
        self::assertSame(2, DB::table('time_clock_entries')->where('organization_id', $org->id)->count());
    }

    public function test_the_database_allows_only_one_open_clock_in_per_member(): void
    {
        [$owner, $org] = $this->member();
        DB::table('time_clock_entries')->insert(['organization_id' => $org->id, 'user_id' => $owner->id, 'clocked_in_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('time_clock_entries')->insert(['organization_id' => $org->id, 'user_id' => $owner->id, 'clocked_in_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_shifts_are_validated_scoped_and_archived(): void
    {
        [$owner, $org] = $this->member();
        [$outsider, $other] = $this->member();
        $team = DB::table('organization_teams')->insertGetId(['organization_id' => $org->id, 'branch_id' => DB::table('organization_branches')->insertGetId(['organization_id' => $org->id, 'name' => 'Main']), 'name' => 'Sales']);
        $foreign = DB::table('organization_teams')->insertGetId(['organization_id' => $other->id, 'branch_id' => DB::table('organization_branches')->insertGetId(['organization_id' => $other->id, 'name' => 'Main']), 'name' => 'Foreign']);
        $base = '/api/v1/organizations/'.$org->id.'/shifts';
        $shift = ['name' => 'Day', 'days' => [1, 2, 3, 4, 5], 'starts' => '09:00', 'ends' => '17:00', 'zone' => 'Asia/Karachi', 'team_ids' => [$team]];
        $this->asMember($owner);

        $created = $this->postJson($base, $shift)->assertCreated()->assertJsonPath('data.teams.0', 'Sales')->json('data.id');
        $this->postJson($base, $shift)->assertStatus(409);
        $this->postJson($base, ['name' => 'Same', 'ends' => '09:00'] + $shift)->assertUnprocessable();
        $this->postJson($base, ['name' => 'Odd', 'days' => [8]] + $shift)->assertUnprocessable();
        $this->postJson($base, ['name' => 'Foreign group', 'team_ids' => [$foreign]] + $shift)->assertUnprocessable();
        $this->postJson($base, ['name' => 'Extra', 'colour' => 'red'] + $shift)->assertUnprocessable();

        $this->patchJson($base.'/'.$created, ['ends' => '09:00'])->assertUnprocessable();
        $this->patchJson($base.'/'.$created, ['ends' => '18:00'])->assertOk()->assertJsonPath('data.ends', '18:00');
        $this->getJson($base)->assertOk()->assertJsonPath('meta.total', 1);

        $this->asMember($outsider);
        $this->getJson($base)->assertNotFound();
        $this->patchJson('/api/v1/organizations/'.$other->id.'/shifts/'.$created, ['ends' => '19:00'])->assertNotFound();

        $this->asMember($owner);
        $this->deleteJson($base.'/'.$created)->assertOk();
        $this->getJson($base)->assertOk()->assertJsonPath('meta.total', 0);
        $this->deleteJson($base.'/'.$created)->assertNotFound();
        $this->postJson($base, $shift)->assertCreated(); // the archived name can be reused
    }

    public function test_timeclock_and_group_hourly_reports_use_real_rows_in_the_report_time_zone(): void
    {
        [$owner, $org] = $this->member();
        [$outsider, $other] = $this->member();
        $this->travelTo(Carbon::parse('2026-12-05T00:00:00Z'));
        $this->asMember($owner);
        $url = '/api/v1/organizations/'.$org->id.'/reports/operations';
        $range = ['from' => '2026-12-04', 'to' => '2026-12-04', 'timezone' => 'Asia/Karachi'];
        $entry = fn (int $tenant, int $user, string $in, ?string $out) => DB::table('time_clock_entries')->insert([
            'organization_id' => $tenant, 'user_id' => $user, 'clocked_in_at' => $in, 'clocked_out_at' => $out, 'created_at' => $in, 'updated_at' => $in]);
        $entry($org->id, $owner->id, '2026-12-04T04:00:00Z', '2026-12-04T08:00:00Z'); // 09:00 to 13:00 in Karachi
        $entry($org->id, $owner->id, '2026-12-04T09:00:00Z', '2026-12-04T10:30:00Z'); // 14:00 to 15:30
        $entry($other->id, $outsider->id, '2026-12-04T04:00:00Z', '2026-12-04T08:00:00Z');
        $entry($org->id, $owner->id, '2026-12-03T04:00:00Z', '2026-12-03T05:00:00Z'); // outside the range

        $daily = $this->postJson($url, $range + ['report' => 'timeclock'])->assertOk();
        $daily->assertJsonPath('data.total', 1)->assertJsonPath('data.rows.0.3', 2)->assertJsonPath('data.rows.0.4', '09:00')
            ->assertJsonPath('data.rows.0.5', '15:30')->assertJsonPath('data.rows.0.6', 19800)->assertJsonPath('data.source', 'workspace');
        $detail = $this->postJson($url, $range + ['report' => 'timeclock-detail'])->assertOk()->assertJsonPath('data.total', 2);
        self::assertStringNotContainsString($outsider->name.'x', $detail->getContent());

        $this->travelBack();
        $this->asMember($owner);
        DB::table('time_clock_entries')->insert(['organization_id' => $org->id, 'user_id' => $owner->id, 'clocked_in_at' => now()->subMinutes(5), 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson($url, ['report' => 'timeclock-status', 'from' => now()->toDateString(), 'to' => now()->toDateString(), 'timezone' => 'UTC'])
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.rows.0.2', '(no group)');

        // Group hourly: calls land in the owner's group and local hour.
        $branch = DB::table('organization_branches')->insertGetId(['organization_id' => $org->id, 'name' => 'Main']);
        $team = DB::table('organization_teams')->insertGetId(['organization_id' => $org->id, 'branch_id' => $branch, 'name' => 'Sales']);
        DB::table('organization_memberships')->where('organization_id', $org->id)->where('user_id', $owner->id)->update(['team_id' => $team]);
        $call = fn (string $at) => DB::table('softphone_calls')->insert(['organization_id' => $org->id, 'user_id' => $owner->id, 'client_ref' => (string) \Illuminate\Support\Str::uuid(),
            'direction' => 'outbound', 'number' => '+15550100', 'outcome' => 'completed', 'duration_seconds' => 30, 'started_at' => $at, 'created_at' => $at]);
        $call('2026-12-04T10:05:00Z');
        $call('2026-12-04T10:40:00Z');
        $hourly = $this->postJson($url, $range + ['report' => 'group-hourly'])->assertOk();
        $hourly->assertJsonPath('data.total', 1)->assertJsonPath('data.rows.0.0', 'Sales')->assertJsonPath('data.rows.0.1', 15)->assertJsonPath('data.rows.0.2', 2);
    }
}
