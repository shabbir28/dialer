<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DashboardKpisTest extends WorkspaceTestCase
{
    public function test_numbers_follow_the_campaign_and_the_date_range_and_never_count_a_bridged_call_twice(): void
    {
        [$admin, $org] = $this->member();
        [, $other] = $this->member();
        $this->asMember($admin);
        $campaigns = '/api/v1/organizations/'.$org->id.'/campaigns';
        $a = $this->postJson($campaigns, ['code' => 'KA', 'name' => 'Alpha', 'kind' => 'outreach', 'options' => ['dial_mode' => 'Ratio', 'requested_status' => 'Active']])->assertCreated()->json('data.id');
        $b = $this->postJson($campaigns, ['code' => 'KB', 'name' => 'Bravo', 'kind' => 'outreach', 'options' => ['dial_mode' => 'Manual', 'requested_status' => 'Draft']])->assertCreated()->json('data.id');
        $agent = function (int $campaign) use ($org): int {
            $user = User::create(['email' => Str::uuid().'@example.test', 'name' => 'Agent', 'password' => Str::random(36), 'platform_role' => 'agent'])->refresh();
            DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => 'viewer']);
            DB::table('campaign_assignments')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'campaign_id' => $campaign, 'created_at' => now()]);

            return $user->id;
        };
        $u1 = $agent($a);
        $u2 = $agent($b);
        $attempt = fn (int $organization, int $campaign, string $outcome, string $number, $at = null) => DB::table('auto_dial_attempts')->insert([
            'organization_id' => $organization, 'campaign_id' => $campaign, 'number' => $number, 'outcome' => $outcome, 'created_at' => $at ?? now()]);
        $attempt($org->id, $a, 'answered', '15550000001');
        $attempt($org->id, $a, 'answered', '15550000002');
        $attempt($org->id, $a, 'no_answer', '15550000003');
        $attempt($org->id, $a, 'refused', '15550000004');
        $attempt($org->id, $a, 'refused', '15550000005');
        $attempt($org->id, $b, 'no_answer', '15550000006');
        $attempt($org->id, $a, 'answered', '15550000007', now()->subDay());
        $attempt($other->id, $a, 'answered', '15550000008'); // another organization: never counted (campaign id is irrelevant to the filter)
        $call = fn (int $user, string $direction, string $outcome, string $number, int $seconds) => DB::table('softphone_calls')->insert([
            'organization_id' => $org->id, 'user_id' => $user, 'client_ref' => (string) Str::uuid(), 'direction' => $direction, 'number' => $number,
            'outcome' => $outcome, 'duration_seconds' => $seconds, 'started_at' => now(), 'created_at' => now()]);
        $call($u1, 'outbound', 'completed', '+1 555 100 0001', 60);
        $call($u1, 'outbound', 'cancelled', '+1 555 100 0002', 0);
        $call($u1, 'inbound', 'completed', '+1 (555) 000-0001', 20); // the agent's side of the dialer call to 15550000001
        $call($u1, 'inbound', 'missed', '+1 555 100 0003', 0);
        $call($u2, 'inbound', 'completed', '+1 555 100 0004', 40);

        $path = '/api/v1/organizations/'.$org->id.'/dashboard/kpis';
        $all = $this->getJson($path)->assertOk()
            ->assertJsonPath('data.scope.label', 'All campaigns')->assertJsonPath('data.window.label', 'Today')
            ->assertJsonPath('data.totals.dialer_calls', 4)->assertJsonPath('data.totals.manual_calls', 2)->assertJsonPath('data.totals.inbound_calls', 2)
            ->assertJsonPath('data.totals.calls', 8)->assertJsonPath('data.totals.answered', 4)->assertJsonPath('data.totals.answer_rate', 50)
            ->assertJsonPath('data.totals.inbound_missed', 1)->assertJsonPath('data.totals.drop_rate', 50)
            ->assertJsonPath('data.totals.talk_calls', 3)->assertJsonPath('data.totals.avg_talk_seconds', 40)
            ->assertJsonPath('data.totals.previous_calls', 1)->assertJsonPath('data.totals.change_percent', 700)
            ->assertJsonStructure(['data' => ['live' => ['active_calls', 'ringing', 'waiting', 'connected', 'agents' => ['total', 'ready', 'on_call', 'wrap_up', 'paused']]]]);
        self::assertCount(2, $all->json('data.campaigns'));

        $this->getJson($path.'?campaign_id='.$a)->assertOk()->assertJsonPath('data.scope.label', 'Alpha')
            ->assertJsonPath('data.totals.calls', 6)->assertJsonPath('data.totals.answered', 3)->assertJsonPath('data.totals.answer_rate', 50)
            ->assertJsonPath('data.totals.drop_rate', 100)->assertJsonPath('data.totals.avg_talk_seconds', 40)->assertJsonPath('data.totals.talk_calls', 2);
        $this->getJson($path.'?campaign_id='.$b)->assertOk()
            ->assertJsonPath('data.totals.dialer_calls', 1)->assertJsonPath('data.totals.calls', 2)->assertJsonPath('data.totals.answered', 1);

        $this->getJson($path.'?range=yesterday')->assertOk()->assertJsonPath('data.window.label', 'Yesterday')
            ->assertJsonPath('data.totals.calls', 1)->assertJsonPath('data.totals.answered', 1)->assertJsonPath('data.totals.drop_rate', null)->assertJsonPath('data.totals.avg_talk_seconds', null);
        $this->getJson($path.'?range=7d')->assertOk()->assertJsonPath('data.totals.calls', 9);
        $today = now()->utc()->toDateString();
        $this->getJson($path.'?range=custom&from='.$today.'&to='.$today)->assertOk()->assertJsonPath('data.totals.calls', 8)->assertJsonPath('data.window.from', $today);
    }

    public function test_bad_input_and_foreign_campaigns_are_refused(): void
    {
        [$admin, $org] = $this->member();
        [, $other] = $this->member();
        $foreign = DB::table('campaigns')->insertGetId(['organization_id' => $other->id, 'code' => 'FX', 'name' => 'Foreign', 'kind' => 'outreach', 'created_at' => now(), 'updated_at' => now()]);
        $this->asMember($admin);
        $path = '/api/v1/organizations/'.$org->id.'/dashboard/kpis';
        $this->getJson($path.'?campaign_id='.$foreign)->assertNotFound();
        $this->getJson($path.'?range=forever')->assertUnprocessable();
        $this->getJson($path.'?range=custom')->assertUnprocessable();
        $this->getJson($path.'?range=custom&from=2026-12-10&to=2026-12-01')->assertUnprocessable();
        $this->getJson($path.'?range=custom&from=2026-01-01&to=2026-12-01')->assertUnprocessable();
        $this->getJson($path.'?surprise=1')->assertUnprocessable();
        $this->getJson('/api/v1/organizations/'.$other->id.'/dashboard/kpis')->assertNotFound();
    }
}
