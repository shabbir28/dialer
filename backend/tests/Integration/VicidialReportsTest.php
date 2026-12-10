<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class VicidialReportsTest extends WorkspaceTestCase
{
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
