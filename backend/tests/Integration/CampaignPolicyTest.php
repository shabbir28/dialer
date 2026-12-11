<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Agents\AgentDialerPolicy;
use App\Modules\Campaigns\CampaignPolicy;
use App\Modules\Identity\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class CampaignPolicyTest extends WorkspaceTestCase
{
    use DatabaseTransactions;

    private int $organization;
    private User $agent;
    private User $super;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->super, $org] = $this->member('owner', 'admin');
        $this->organization = $org->id;
        [$this->agent] = $this->member('owner', 'operator');
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $this->agent->id, 'role' => 'owner']);
    }

    private function campaign(array $options, bool $assign = true): int
    {
        $id = DB::table('campaigns')->insertGetId(['organization_id' => $this->organization, 'code' => 'C'.++$this->seq, 'name' => 'Campaign '.$this->seq,
            'kind' => 'outreach', 'current_version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $version = DB::table('campaign_configuration_versions')->insertGetId(['registry_id' => $id, 'version' => 1, 'base_version' => 0,
            'desired_state' => 'active', 'rollback_plan' => 'none', 'review_state' => 'published', 'author_id' => $this->super->id,
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('campaign_version_options')->insert(['version_id' => $version, 'options' => json_encode((object) $options)]);
        if ($assign) {
            DB::table('campaign_assignments')->insert(['organization_id' => $this->organization, 'user_id' => $this->agent->id, 'campaign_id' => $id, 'created_at' => now()]);
        }

        return $id;
    }

    private function timeCondition(array $fields): int
    {
        return DB::table('configuration_records')->insertGetId(['organization_id' => $this->organization, 'kind' => 'time-conditions',
            'name' => 'Hours '.++$this->seq, 'fields' => json_encode($fields), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function policy(): CampaignPolicy
    {
        return app(CampaignPolicy::class);
    }

    public function test_unassigned_members_and_super_admins_are_not_restricted(): void
    {
        self::assertSame([], $this->policy()->forMember($this->agent, $this->organization)['denied']);
        $this->campaign(['permit_manual' => 'Deny'], false);
        self::assertSame([], $this->policy()->forMember($this->agent, $this->organization)['denied']);
        $this->campaign(['permit_pause' => 'Deny'], true);
        self::assertSame([], $this->policy()->forMember($this->super, $this->organization)['denied']);
    }

    public function test_permit_options_remove_dialer_permissions_and_most_restrictive_campaign_wins(): void
    {
        $this->campaign(['permit_transfer' => 'Deny', 'permit_hangup' => 'Allow']);
        $this->campaign(['permit_pause' => 'Deny', 'allow_manual' => false]);
        $denied = $this->policy()->forMember($this->agent, $this->organization)['denied'];
        sort($denied);
        self::assertSame(['manual_dial', 'pause', 'transfer'], $denied);

        $state = app(AgentDialerPolicy::class)->state($this->organization, $this->agent);
        self::assertContains('hangup', $state['permissions']);
        self::assertNotContains('transfer', $state['permissions']);
        $this->expectException(HttpException::class);
        try {
            app(AgentDialerPolicy::class)->authorize($state, 'pause');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
            throw $e;
        }
    }

    public function test_enforce_hours_closes_manual_dialing_outside_the_time_condition_and_fails_closed(): void
    {
        $at = CarbonImmutable::parse('2026-12-09 10:00:00', 'UTC'); // Wednesday
        $open = $this->timeCondition(['days' => 'Weekdays', 'opens' => '09:00', 'closes' => '17:00', 'zone' => 'UTC']);
        $closed = $this->timeCondition(['days' => 'Weekends', 'opens' => '09:00', 'closes' => '17:00', 'zone' => 'UTC']);

        $this->campaign(['enforce_hours' => true, 'time_condition' => (string) $open]);
        self::assertFalse($this->policy()->forMember($this->agent, $this->organization, $at)['hours_closed']);

        $second = $this->campaign(['enforce_hours' => true, 'time_condition' => (string) $closed]);
        $result = $this->policy()->forMember($this->agent, $this->organization, $at);
        self::assertTrue($result['hours_closed']);
        self::assertContains('manual_dial', $result['denied']);

        DB::table('campaign_assignments')->where('campaign_id', $second)->delete();
        $this->campaign(['enforce_hours' => true]); // no time condition chosen: closed, never open
        self::assertTrue($this->policy()->forMember($this->agent, $this->organization, $at)['hours_closed']);
    }

    public function test_enforce_hours_off_ignores_the_time_condition(): void
    {
        $closed = $this->timeCondition(['days' => 'Weekends', 'opens' => '09:00', 'closes' => '17:00', 'zone' => 'UTC']);
        $this->campaign(['enforce_hours' => false, 'time_condition' => (string) $closed]);
        self::assertFalse($this->policy()->forMember($this->agent, $this->organization, CarbonImmutable::parse('2026-12-09 10:00:00', 'UTC'))['hours_closed']);
    }

    public function test_approved_manual_only_is_reported_for_assigned_members(): void
    {
        $this->campaign(['approved_manual_only' => true]);
        self::assertTrue($this->policy()->forMember($this->agent, $this->organization)['approved_manual_only']);
        self::assertFalse($this->policy()->forMember($this->super, $this->organization)['approved_manual_only']);
    }

    public function test_schedule_rules_and_time_zones(): void
    {
        $fields = ['zone' => 'America/New_York', 'schedule' => [
            ['kind' => 'Weekly', 'days' => [1, 2, 3, 4, 5], 'opens' => '09:00', 'closes' => '17:00'],
            ['kind' => 'Holiday', 'date' => '2026-12-25'],
            ['kind' => 'Custom', 'date' => '2026-12-26', 'opens' => '10:00', 'closes' => '12:00'],
        ]];
        $local = static fn (string $time): CarbonImmutable => CarbonImmutable::parse($time, 'UTC')->setTimezone('America/New_York');
        self::assertTrue(CampaignPolicy::windowOpen($fields, $local('2026-12-09 15:00:00')));  // Wed 10:00 New York
        self::assertFalse(CampaignPolicy::windowOpen($fields, $local('2026-12-09 22:30:00'))); // Wed 17:30 New York
        self::assertTrue(CampaignPolicy::windowOpen($fields, $local('2026-12-09 14:00:00')));  // 09:00 New York: the opening minute is open
        self::assertFalse(CampaignPolicy::windowOpen($fields, $local('2026-12-09 13:59:00'))); // 08:59 New York
        self::assertFalse(CampaignPolicy::windowOpen($fields, $local('2026-12-25 15:00:00'))); // Friday holiday
        self::assertFalse(CampaignPolicy::windowOpen($fields, $local('2026-12-27 15:00:00'))); // Sunday, no rule
        self::assertTrue(CampaignPolicy::windowOpen($fields, $local('2026-12-26 16:00:00')));  // Saturday custom date 11:00
        self::assertFalse(CampaignPolicy::windowOpen($fields, $local('2026-12-26 18:00:00'))); // Saturday custom date 13:00
    }
}
