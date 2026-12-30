<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Dialing\CampaignDialerSettings;
use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DialerSettingsTest extends WorkspaceTestCase
{
    private int $org;
    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        [$super, $organization] = $this->member();
        $this->org = $organization->id;
        $this->super = $super;
        $this->asMember($super);
    }

    private function campaign(?int $parent = null): int
    {
        return $this->postJson('/api/v1/organizations/'.$this->org.'/campaigns', ['code' => 'D'.Str::upper(Str::random(5)), 'name' => 'Whole '.Str::random(4), 'kind' => 'outreach']
            + ($parent === null ? [] : ['parent_id' => $parent]))->assertCreated()->json('data.id');
    }

    private function url(string $suffix = ''): string
    {
        return '/api/v1/organizations/'.$this->org.'/dialer-settings'.$suffix;
    }

    public function test_the_dial_level_ladder_gives_ten_calls_for_level_one_and_grows_to_level_25(): void
    {
        self::assertSame([1, 15, 20, 30, 45, 60, 80, 100], array_map(fn (int $l): int => CampaignDialerSettings::hopperTarget($l), range(1, 8)));
        self::assertSame(600, CampaignDialerSettings::hopperTarget(25));
        self::assertCount(25, array_unique(array_map(fn (int $l): int => CampaignDialerSettings::hopperTarget($l), range(1, 25))));
        self::assertGreaterThan(CampaignDialerSettings::hopperTarget(24), CampaignDialerSettings::hopperTarget(25));
    }

    public function test_settings_are_listed_saved_validated_and_kept_per_whole_campaign(): void
    {
        $campaign = $this->campaign();
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.campaigns.0.id', $campaign)->assertJsonPath('data.campaigns.0.saved', false)
            ->assertJsonPath('data.campaigns.0.dial_timeout', 37)->assertJsonPath('data.options.dial_levels.0.calls', 1)
            ->assertJsonPath('data.options.timeout', ['min' => 1, 'max' => 60, 'default' => 37]);

        $body = ['dial_level' => 3, 'dial_timeout' => 30, 'time_zones' => ['central'], 'states' => ['TX', 'OK']];
        $this->putJson($this->url('/'.$campaign), $body)->assertOk()->assertJsonPath('data.hopper_target', 20)->assertJsonPath('data.states', ['TX', 'OK']);
        $this->getJson($this->url())->assertJsonPath('data.campaigns.0.saved', true)->assertJsonPath('data.campaigns.0.dial_level', 3);
        $this->assertDatabaseHas('campaign_dialer_settings', ['campaign_id' => $campaign, 'dial_level' => 3, 'dial_timeout' => 30]);

        foreach ([['dial_level' => 26], ['dial_level' => 0], ['dial_timeout' => 0], ['dial_timeout' => 61], ['time_zones' => ['mars']], ['states' => ['ZZ']]] as $bad) {
            $this->putJson($this->url('/'.$campaign), $bad + $body)->assertUnprocessable();
        }
        $this->putJson($this->url('/'.$campaign), ['dial_level' => 2])->assertUnprocessable();
    }

    public function test_calls_per_round_is_set_per_whole_campaign_and_kept_when_another_screen_saves(): void
    {
        $campaign = $this->campaign();
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.campaigns.0.calls_per_round', 30)
            ->assertJsonPath('data.options.calls_per_round.default', 30)->assertJsonPath('data.options.calls_per_round.max', 100);

        $body = ['dial_level' => 6, 'dial_timeout' => 37, 'time_zones' => [], 'states' => []];
        $this->putJson($this->url('/'.$campaign), $body + ['calls_per_round' => 10])->assertOk()->assertJsonPath('data.calls_per_round', 10);
        $this->assertDatabaseHas('campaign_dialer_settings', ['campaign_id' => $campaign, 'calls_per_round' => 10]);
        // The Dialer Settings and AMD screens send no calls per round: the campaign keeps its own.
        $this->putJson($this->url('/'.$campaign), ['dial_level' => 7] + $body)->assertOk()->assertJsonPath('data.calls_per_round', 10);
        $this->getJson($this->url())->assertJsonPath('data.campaigns.0.calls_per_round', 10);

        foreach ([0, 101, '20', 2.5] as $bad) {
            $this->putJson($this->url('/'.$campaign), $body + ['calls_per_round' => $bad])->assertUnprocessable();
        }
        $this->assertDatabaseHas('campaign_dialer_settings', ['campaign_id' => $campaign, 'calls_per_round' => 10]);
    }

    public function test_vicidial_rules_are_off_until_switched_on_and_kept_when_another_screen_saves(): void
    {
        $campaign = $this->campaign();
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.campaigns.0.vicidial_rules', false);
        $body = ['dial_level' => 2, 'dial_timeout' => 37, 'time_zones' => [], 'states' => []];
        $this->putJson($this->url('/'.$campaign), $body + ['vicidial_rules' => true])->assertOk()->assertJsonPath('data.vicidial_rules', true);
        // Call Monitoring, Dialer Settings and AMD send no vicidial_rules: the switch stays as it was.
        $this->putJson($this->url('/'.$campaign), ['dial_level' => 3] + $body)->assertOk()->assertJsonPath('data.vicidial_rules', true);
        $this->getJson($this->url())->assertJsonPath('data.campaigns.0.vicidial_rules', true);
        $this->putJson($this->url('/'.$campaign), $body + ['vicidial_rules' => 'yes'])->assertUnprocessable();
        $this->putJson($this->url('/'.$campaign), $body + ['vicidial_rules' => false])->assertOk()->assertJsonPath('data.vicidial_rules', false);
    }

    public function test_a_group_has_no_settings_of_its_own_and_other_organizations_are_not_reachable(): void
    {
        $whole = $this->campaign();
        $group = $this->campaign($whole);
        $body = ['dial_level' => 1, 'dial_timeout' => 37, 'time_zones' => [], 'states' => []];
        $this->putJson($this->url('/'.$group), $body)->assertNotFound();
        $this->getJson($this->url())->assertJsonCount(1, 'data.campaigns');
        [, $other] = $this->member();
        $this->putJson('/api/v1/organizations/'.$other->id.'/dialer-settings/'.$whole, $body)->assertNotFound();
    }

    public function test_only_members_with_monitoring_manage_can_open_it(): void
    {
        $campaign = $this->campaign();
        $id = $this->postJson('/api/v1/identity/users', ['name' => 'Plain agent', 'email' => 'ds.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678',
            'role' => 'agent', 'organization_id' => $this->org])->assertCreated()->json('data.id');
        $this->asMember(User::findOrFail($id));
        $this->getJson($this->url())->assertForbidden();
        $this->getJson($this->url('/hopper'))->assertForbidden();
        $this->putJson($this->url('/'.$campaign), ['dial_level' => 1, 'dial_timeout' => 37, 'time_zones' => [], 'states' => []])->assertForbidden();
    }

    public function test_the_hopper_shows_ringing_answered_and_rung_out_calls_with_masked_numbers_and_na_disposition(): void
    {
        $campaign = $this->campaign();
        $list = DB::table('lead_lists')->insertGetId(['organization_id' => $this->org, 'name' => 'L', 'fields' => '[]']);
        $mk = function (string $number, string $outcome, int $secondsAgo) use ($campaign, $list): void {
            $lead = DB::table('lead_records')->insertGetId(['organization_id' => $this->org, 'list_id' => $list, 'subject_ref' => 'sub_'.Str::lower(Str::random(8)),
                'attributes' => json_encode(['phone_number' => $number, 'state' => 'TX']), 'provenance' => 'lab']);
            DB::table('auto_dial_attempts')->insert(['organization_id' => $this->org, 'campaign_id' => $campaign, 'lead_record_id' => $lead, 'number' => $number, 'outcome' => $outcome,
                'ring_seconds' => 37, 'created_at' => now()->subSeconds($secondsAgo)]);
        };
        $mk('14155550101', 'placed', 5);
        $mk('14155550102', 'answered', 20);
        $mk('14155550103', 'placed', 600);
        $mk('14155550104', 'refused', 10);

        $response = $this->getJson($this->url('/hopper'))->assertOk();
        $calls = collect($response->json('data.calls'))->keyBy('number');
        self::assertCount(3, $calls, 'refused attempts are not calls');
        self::assertSame('ringing', $calls['••••0101']['status']);
        self::assertNull($calls['••••0101']['disposition']);
        self::assertSame('TX', $calls['••••0101']['state']);
        self::assertSame('answered', $calls['••••0102']['status']);
        self::assertSame('no_answer', $calls['••••0103']['status']);
        self::assertSame('NA', $calls['••••0103']['disposition']);
        $response->assertJsonPath('data.summary.ringing', 1)->assertJsonPath('data.summary.answered_today', 1)->assertJsonPath('data.summary.no_answer_today', 1);
        self::assertStringNotContainsString('14155550101', $response->getContent());
    }

    public function test_the_hopper_lists_the_switched_on_lead_lists_the_next_leads_and_why_nothing_is_dialed(): void
    {
        $campaign = $this->campaign();
        $empty = DB::table('lead_lists')->insertGetId(['organization_id' => $this->org, 'name' => 'Empty list', 'fields' => '[]']);
        $full = DB::table('lead_lists')->insertGetId(['organization_id' => $this->org, 'name' => 'Full list', 'fields' => '[]']);
        foreach (['14155550111', '14155550112', '14155550113'] as $number) {
            DB::table('lead_records')->insert(['organization_id' => $this->org, 'list_id' => $full, 'subject_ref' => 'sub_'.Str::lower(Str::random(8)),
                'attributes' => json_encode(['phone_number' => $number, 'state' => 'TX']), 'provenance' => 'authorized-import']);
        }
        foreach ([[$empty, true], [$full, true]] as [$list, $active]) {
            DB::table('configuration_records')->insert(['organization_id' => $this->org, 'kind' => 'list-preferences', 'name' => (string) $list, 'version' => 1,
                'fields' => json_encode(['campaign_id' => $campaign, 'active' => $active])]);
        }

        $row = collect($this->getJson($this->url('/hopper'))->assertOk()->json('data.queue'))->firstWhere('campaign_id', $campaign);
        $lists = collect($row['lists'])->keyBy('name');
        self::assertSame(0, $lists['Empty list']['leads']);
        self::assertSame(3, $lists['Full list']['leads']);
        self::assertSame(3, $lists['Full list']['left']);
        self::assertSame(['••••0111', '••••0112', '••••0113'], array_column($row['next'], 'number'));
        self::assertTrue(collect($row['blockers'])->contains(fn (string $why): bool => str_contains($why, 'Empty list') && str_contains($why, 'no leads')));
        self::assertTrue(collect($row['blockers'])->contains(fn (string $why): bool => str_contains($why, 'Active mode') || str_contains($why, 'signed in')));
    }
}
