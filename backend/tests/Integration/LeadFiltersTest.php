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
}
