<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Leads\LeadFilterMatcher;
use Illuminate\Support\Facades\DB;

final class LeadFiltersTest extends WorkspaceTestCase
{
    private int $org;

    private function boot(): void
    {
        [$admin, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($admin);
    }

    private function url(string $tail = ''): string
    {
        return '/api/v1/organizations/'.$this->org.'/filters'.$tail;
    }

    private function body(array $more = []): array
    {
        return ['code' => 'TX_ONLY', 'name' => 'Texas leads', 'rules' => [['field' => 'state', 'operator' => 'is any of', 'values' => ['TX', 'OK']]], ...$more];
    }

    public function test_filters_are_created_read_changed_and_deleted(): void
    {
        $this->boot();
        $this->postJson($this->url(), $this->body(['comments' => 'South']))->assertCreated()->assertJsonPath('data.revision', 1);
        $this->postJson($this->url(), $this->body())->assertStatus(422);
        $this->postJson($this->url(), $this->body(['code' => 'NONE']))->assertStatus(422);
        $this->postJson($this->url(), $this->body(['code' => 'EMPTY', 'rules' => []]))->assertStatus(422);
        $this->postJson($this->url(), $this->body(['code' => 'BADOP', 'rules' => [['field' => 'state', 'operator' => 'sql', 'values' => ['x']]]]))->assertStatus(422);
        $this->assertCount(1, $this->getJson($this->url())->assertOk()->json('data'));
        $edit = array_diff_key($this->body(['name' => 'Renamed', 'expected_revision' => 1]), ['code' => 1]);
        $this->putJson($this->url('/TX_ONLY'), $edit)->assertOk()->assertJsonPath('data.revision', 2)->assertJsonPath('data.name', 'Renamed');
        $this->putJson($this->url('/TX_ONLY'), $edit)->assertStatus(409);
        $this->deleteJson($this->url('/TX_ONLY'))->assertOk();
        $this->getJson($this->url('/TX_ONLY'))->assertNotFound();
    }

    public function test_the_preview_counts_the_leads_a_filter_lets_through(): void
    {
        $this->boot();
        $this->postJson($this->url(), $this->body())->assertCreated();
        $list = DB::table('lead_lists')->insertGetId(['organization_id' => $this->org, 'name' => 'F list', 'fields' => '[]']);
        foreach (['TX', 'ok', 'CA', null] as $i => $state) {
            DB::table('lead_records')->insert(['organization_id' => $this->org, 'list_id' => $list, 'subject_ref' => 'sub_f'.$i,
                'attributes' => json_encode($state === null ? ['phone_number' => '1'] : ['state' => $state]), 'provenance' => 'lab']);
        }
        $this->postJson($this->url('/TX_ONLY/preview'), ['list_id' => $list])->assertOk()->assertJsonPath('data.matched', 2)->assertJsonPath('data.total', 4);
    }

    public function test_the_matcher_follows_every_operator(): void
    {
        $lead = ['state' => 'TX', 'zip' => '75001', 'phone_number' => '2025551212'];
        $rule = fn (string $field, string $op, array $values): array => [['field' => $field, 'operator' => $op, 'values' => $values]];
        $this->assertTrue(LeadFilterMatcher::matches($lead, $rule('state', 'is exactly', ['tx'])));
        $this->assertFalse(LeadFilterMatcher::matches($lead, $rule('state', 'is anything but', ['TX'])));
        $this->assertTrue(LeadFilterMatcher::matches($lead, $rule('zip', 'starts with', ['750'])));
        $this->assertTrue(LeadFilterMatcher::matches($lead, $rule('phone_number', 'contains any of', ['555'])));
        $this->assertFalse(LeadFilterMatcher::matches($lead, $rule('phone_number', 'contains none of', ['555'])));
        $this->assertTrue(LeadFilterMatcher::matches($lead, $rule('state', 'is none of', ['CA', 'NY'])));
        $this->assertFalse(LeadFilterMatcher::matches($lead, $rule('city', 'is none of', ['x'])), 'a missing value never matches');
        $this->assertFalse(LeadFilterMatcher::matches($lead, [...$rule('state', 'is exactly', ['TX']), ...$rule('zip', 'is exactly', ['1'])]));
    }

    public function test_vicidial_filter_sql_is_checked_when_saved_and_counts_the_leads_it_lets_through(): void
    {
        $this->boot();
        $list = DB::table('lead_lists')->insertGetId(['organization_id' => $this->org, 'name' => 'SQL list', 'fields' => '[]']);
        $leads = [
            // phone as uploaded, state, postal code, status, calls, last call days ago
            ['+1 (415) 555-0101', 'CA', '94016', 'NEW', 0, null],
            ['4155550102', 'TX', '75001', 'DROP', 1, 1],
            ['14155550103', 'TX', '75002', 'drop', 2, 5],
            ['2125550104', 'NY', '10001', 'NA', 3, 1],
            ['2125550105', 'OH', null, 'SALE', 1, 10],
        ];
        foreach ($leads as $i => [$phone, $state, $zip, $status, $calls, $daysAgo]) {
            DB::table('lead_records')->insert(['organization_id' => $this->org, 'list_id' => $list, 'subject_ref' => 'sub_sql'.$i, 'provenance' => 'lab',
                'attributes' => json_encode(array_filter(['phone_number' => $phone, 'state' => $state, 'postal_code' => $zip])),
                'dial_status' => $status, 'called_count' => $calls, 'last_called_at' => $daysAgo === null ? null : now()->subDays($daysAgo)]);
        }
        $count = function (string $code, string $sql) use ($list): int {
            $this->postJson($this->url(), ['code' => $code, 'name' => $code, 'sql' => $sql])->assertCreated()->assertJsonPath('data.sql', $sql);

            return $this->postJson($this->url('/'.$code.'/preview'), ['list_id' => $list])->assertOk()->assertJsonPath('data.total', 5)->json('data.matched');
        };

        // Area codes: the national number, however it was uploaded.
        $this->assertSame(3, $count('ACA-6-STATES', "LEFT(phone_number,3) IN ('415','305')"));
        $this->assertSame(2, $count('PREFIX', "LEFT(phone_number,6)IN('212555')"));
        // VICIdial's "72 hour drop" filter: a DROP lead only after three days (status compares without case); every other lead.
        $this->assertSame(4, $count('DROP72HOUR', "( ( (status='DROP') and (last_local_call_time < CONCAT(DATE_ADD(CURDATE(), INTERVAL -3 DAY),' ',CURTIME()) ) ) or (status != 'DROP') )"));
        $this->assertSame(2, $count('CALLS', 'called_count > 1 and called_count < 4'));
        $this->assertSame(2, $count('ZIP', "postal_code LIKE '7500%'"));
        $this->assertSame(2, $count('NOT_TX', "state NOT IN ('tx', 'oh') AND vicidial_list.list_id = ".$list));
        $this->assertSame(1, $count('NO_ZIP', 'postal_code IS NULL'));
        $this->assertSame(1, $count('NEVER', "last_local_call_time < '2010-01-01'"));

        // SQL that is not a filter is refused with the reason, and nothing is saved.
        foreach (["1; DROP TABLE users", "phone_number = 'x' union select 1", 'pg_sleep(5) = 1', "LEFT(phone_number,3 IN ('415')", "state = 'TX"] as $bad) {
            $this->postJson($this->url(), ['code' => 'BAD', 'name' => 'Bad', 'sql' => $bad])->assertStatus(422)->assertJsonValidationErrors('sql', 'error.details');
        }
        $this->assertDatabaseMissing('lead_filters', ['organization_id' => $this->org, 'code' => 'BAD']);
        $this->postJson($this->url(), ['code' => 'EMPTYSQL', 'name' => 'Empty', 'sql' => '  '])->assertStatus(422);

        // Changing a filter checks its SQL again; an older condition list can become SQL.
        $this->postJson($this->url(), $this->body())->assertCreated();
        $this->putJson($this->url('/TX_ONLY'), ['expected_revision' => 1, 'name' => 'Texas', 'sql' => "state = 'TX'"])->assertOk()->assertJsonPath('data.sql', "state = 'TX'");
        $this->assertSame(2, $this->postJson($this->url('/TX_ONLY/preview'), ['list_id' => $list])->json('data.matched'));
        $this->putJson($this->url('/TX_ONLY'), ['expected_revision' => 2, 'name' => 'Texas', 'sql' => "state = "])->assertStatus(422);
    }

    public function test_a_filter_with_thousands_of_prefixes_like_vicidials_prefix_filter_is_kept_and_counted(): void
    {
        $this->boot();
        $list = DB::table('lead_lists')->insertGetId(['organization_id' => $this->org, 'name' => 'Prefix list', 'fields' => '[]']);
        foreach (['2022040101', '+1 (267) 708-1234', '3055550000'] as $i => $phone) {
            DB::table('lead_records')->insert(['organization_id' => $this->org, 'list_id' => $list, 'subject_ref' => 'sub_px'.$i, 'provenance' => 'lab', 'attributes' => json_encode(['phone_number' => $phone])]);
        }
        $prefixes = array_map(fn (int $n): string => "'".(202000 + $n)."'", range(0, 7277));
        $sql = 'LEFT(phone_number,6)IN('.implode(',', [...$prefixes, "'267708'"]).')';
        $this->assertGreaterThan(60000, strlen($sql));
        $this->postJson($this->url(), ['code' => 'PREFIX', 'name' => 'Prefix', 'sql' => $sql])->assertCreated();
        $this->assertSame(2, $this->postJson($this->url('/PREFIX/preview'), ['list_id' => $list])->assertOk()->json('data.matched'));
    }
}
