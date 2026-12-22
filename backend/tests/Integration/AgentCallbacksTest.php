<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AgentCallbacksTest extends WorkspaceTestCase
{
    private function lead(int $org, string $phone, string $name): void
    {
        $list = DB::table('lead_lists')->where('organization_id', $org)->value('id')
            ?? DB::table('lead_lists')->insertGetId(['organization_id' => $org, 'name' => 'CB list', 'fields' => '[]']);
        DB::table('lead_records')->insert(['organization_id' => $org, 'list_id' => $list, 'subject_ref' => 'sub_'.Str::lower(Str::random(8)),
            'attributes' => json_encode(['phone_number' => $phone, 'first_name' => $name]), 'provenance' => 'lab']);
    }

    private function agent(int $org, int $campaign, string $name): User
    {
        $id = $this->postJson('/api/v1/identity/users', ['name' => $name, 'email' => Str::lower($name).'.'.Str::lower(Str::random(6)).'@goconnectivo.com',
            'password' => 'Agent-12345678', 'role' => 'agent', 'organization_id' => $org])->assertCreated()->json('data.id');
        $this->putJson('/api/v1/organizations/'.$org.'/campaign-assignments/'.$id, ['campaign_ids' => [$campaign]])->assertOk();
        // VICIdial's default is Agent-Only Callbacks 0; these agents are allowed to schedule callbacks for themselves.
        $this->putJson('/api/v1/identity/users/'.$id.'/settings', ['vicidial' => ['agentonly_callbacks' => '1']])->assertOk();

        return User::find($id);
    }

    public function test_next_dial_my_callbacks_serves_a_due_callback_first_and_a_saved_call_finishes_it(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id;
        $campaign = $this->postJson($base.'/campaigns', ['code' => 'ND', 'name' => 'Next dial', 'kind' => 'outreach', 'options' => ['vicidial' => [
            'scheduled_callbacks' => 'Y', 'next_dial_my_callbacks' => 'ENABLED']]])->assertCreated()->json('data.id');
        $this->lead($org->id, '3055550201', 'Due');
        $agent = $this->agent($org->id, $campaign, 'Dana');
        $service = app(\App\Modules\Agents\AgentCallbacks::class);
        $this->assertSame([], $service->dueSubjects($agent, $org->id), 'nothing is due yet');

        $made = $service->schedule($agent, $org->id, '3055550201', \Carbon\CarbonImmutable::now()->addMinute(), null, true);
        $this->assertSame([], $service->dueSubjects($agent, $org->id), 'a future callback is not due');
        DB::table('requested_callbacks')->where('id', $made['id'])->update(['requested_at' => now()->subMinute()]);
        $subjects = $service->dueSubjects($agent, $org->id);
        $this->assertCount(1, $subjects);

        $service->startFor($agent, $org->id, $subjects[0]);
        $this->assertSame('LIVE', DB::table('requested_callbacks')->where('id', $made['id'])->value('status'));
        $this->assertSame([], $service->dueSubjects($agent, $org->id), 'a started callback is not served again');
        $service->finishFor($agent, $org->id, '3055550201');
        $this->assertSame('DONE', DB::table('requested_callbacks')->where('id', $made['id'])->value('status'));

        // The option off: nothing is served first.
        DB::table('requested_callbacks')->where('id', $made['id'])->update(['status' => 'ACTIVE']);
        $this->asMember($super);
        $this->putJson('/api/v1/identity/users/'.$agent->id.'/settings', ['vicidial' => ['next_dial_my_callbacks' => 'DISABLED']])->assertOk();
        $this->assertSame([], $service->dueSubjects($agent->refresh(), $org->id));
    }

    public function test_an_agent_schedules_sees_and_finishes_callbacks_as_the_campaign_allows(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id;
        $campaign = $this->postJson($base.'/campaigns', ['code' => 'CB', 'name' => 'Callbacks', 'kind' => 'outreach', 'options' => ['vicidial' => [
            'scheduled_callbacks' => 'Y', 'callback_days_limit' => '3', 'callback_active_limit' => '2', 'callback_useronly_move_minutes' => '30',
            'scheduled_callbacks_count' => 'LIVE', 'my_callback_option' => 'CHECKED', 'scheduled_callbacks_alert' => 'RED']]])->assertCreated()->json('data.id');
        $this->lead($org->id, '3055550101', 'Maria');
        $this->lead($org->id, '3055550102', 'Jose');
        $this->lead($org->id, '3055550103', 'Ana');
        $this->lead($org->id, '3055550104', 'Luis');
        $ann = $this->agent($org->id, $campaign, 'Ann');
        $bob = $this->agent($org->id, $campaign, 'Bob');
        $when = fn (string $modify) => now()->modify($modify)->utc()->format('Y-m-d\TH:i:s\Z');

        $this->asMember($ann);
        $url = $base.'/softphone/callbacks';
        $listing = $this->getJson($url)->assertOk()->json('data');
        $this->assertSame([[], 'RED', true, 3], [$listing['items'], $listing['alert'], $listing['settings']['my_callback_default'], $listing['settings']['days_limit']]);

        // Rules: lead record needed, days limit, then the callback is created.
        $this->postJson($url, ['number' => '3055559999', 'scheduled_at' => $when('+1 hour'), 'comments' => null, 'user_only' => false])->assertStatus(422);
        $this->postJson($url, ['number' => '3055550101', 'scheduled_at' => $when('+5 days'), 'comments' => null, 'user_only' => false])->assertStatus(422);
        $mine = $this->postJson($url, ['number' => '13055550101', 'scheduled_at' => $when('+2 hours'), 'comments' => 'Call after lunch', 'user_only' => true])
            ->assertCreated()->assertJsonPath('data.name', 'Maria')->assertJsonPath('data.mine', true)->json('data.id');
        $anyone = $this->postJson($url, ['number' => '3055550102', 'scheduled_at' => $when('+1 hour'), 'comments' => null, 'user_only' => false])->assertCreated()->json('data.id');
        // Active Limit 2 counts only callbacks for yourself: a second one fits, a third does not, but one for anyone still does.
        $this->postJson($url, ['number' => '3055550103', 'scheduled_at' => $when('+1 hour'), 'comments' => null, 'user_only' => true])->assertCreated();
        $this->postJson($url, ['number' => '3055550104', 'scheduled_at' => $when('+1 hour'), 'comments' => null, 'user_only' => true])->assertStatus(422)->assertJsonValidationErrors('user_only', 'error.details');
        $anyoneToo = $this->postJson($url, ['number' => '3055550104', 'scheduled_at' => $when('+1 hour'), 'comments' => null, 'user_only' => false])->assertCreated()->json('data.id');

        // Bob sees only the callback made for anyone; user-only ones stay private until they are long overdue.
        $this->asMember($bob);
        $this->assertEqualsCanonicalizing([$anyone, $anyoneToo], array_column($this->getJson($url)->json('data.items'), 'id'));
        DB::table('requested_callbacks')->where('id', $mine)->update(['requested_at' => now()->subMinutes(45)]);
        $seen = array_column($this->getJson($url)->json('data.items'), 'id');
        $this->assertContains($mine, $seen, 'overdue user-only moves to anyone');
        $this->assertContains($anyone, $seen);
        $this->putJson($url.'/'.$mine, ['status' => 'CANCELLED'])->assertForbidden();
        $this->putJson($url.'/'.$anyone, ['status' => 'LIVE'])->assertOk();

        // The one Bob started is his: Ann no longer sees it. Finishing it removes it from his list.
        $this->asMember($ann);
        $this->assertNotContains($anyone, array_column($this->getJson($url)->json('data.items'), 'id'));
        $this->asMember($bob);
        $this->putJson($url.'/'.$anyone, ['status' => 'DONE'])->assertOk();
        $this->assertNotContains($anyone, array_column($this->getJson($url)->json('data.items'), 'id'));
        $this->putJson($url.'/'.$anyone, ['status' => 'WRONG'])->assertStatus(422);

        // Agent-Only Callbacks 0 forbids user-only; Scheduled Callbacks 0 forbids callbacks altogether.
        $this->asMember($super);
        $this->putJson('/api/v1/identity/users/'.$ann->id.'/settings', ['vicidial' => ['agentonly_callbacks' => '0']])->assertOk();
        $this->asMember($ann);
        $this->postJson($url, ['number' => '3055550101', 'scheduled_at' => $when('+1 hour'), 'comments' => null, 'user_only' => true])->assertStatus(422);
        $this->asMember($super);
        $this->putJson('/api/v1/identity/users/'.$ann->id.'/settings', ['vicidial' => ['scheduled_callbacks' => '0']])->assertOk();
        $this->asMember($ann);
        $this->postJson($url, ['number' => '3055550101', 'scheduled_at' => $when('+1 hour'), 'comments' => null, 'user_only' => false])->assertStatus(422);
    }

    private function callbackCampaign(int $org, array $settings): int
    {
        return (int) $this->postJson('/api/v1/organizations/'.$org.'/campaigns', ['code' => 'X'.Str::upper(Str::random(5)), 'name' => 'Rules', 'kind' => 'outreach',
            'options' => ['vicidial' => ['scheduled_callbacks' => 'Y'] + $settings]])->assertCreated()->json('data.id');
    }

    public function test_hours_block_display_days_calltime_block_and_a_suppressed_number_shape_the_list(): void
    {
        // Display Days counts calendar days: run at midday so "+1 hour" is still today whenever the suite runs.
        $this->travelTo(now()->utc()->setTime(12, 0));
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id;
        $campaign = $this->callbackCampaign($org->id, ['callback_hours_block' => '2', 'callback_display_days' => '1']);
        foreach (['3055550301', '3055550302', '3055550303', '3055550304'] as $i => $phone) {
            $this->lead($org->id, $phone, 'Lead'.$i);
        }
        $ann = $this->agent($org->id, $campaign, 'Ann');
        $this->asMember($ann);
        $url = $base.'/softphone/callbacks';
        $when = fn (string $modify) => now()->modify($modify)->utc()->format('Y-m-d\TH:i:s\Z');
        $hidden = $this->postJson($url, ['number' => '3055550301', 'scheduled_at' => $when('+1 hour'), 'comments' => null, 'user_only' => true])->assertCreated()->json('data.id');
        $far = $this->postJson($url, ['number' => '3055550302', 'scheduled_at' => $when('+3 days'), 'comments' => null, 'user_only' => false])->assertCreated()->json('data.id');
        $soon = $this->postJson($url, ['number' => '3055550303', 'scheduled_at' => $when('+5 minutes'), 'comments' => null, 'user_only' => false])->assertCreated()->json('data.id');
        $seen = fn () => array_column($this->getJson($url)->assertOk()->json('data.items'), 'id');
        $this->assertSame([$soon], $seen(), 'Hours Block hides a fresh USERONLY callback; Display Days hides a far one');
        DB::table('requested_callbacks')->where('id', $hidden)->update(['set_at' => now()->subHours(3)]);
        $this->assertContains($hidden, $seen(), 'after the block the USERONLY callback shows');

        // A number suppressed after the callback was set is not offered any more.
        $subject = DB::table('requested_callbacks')->where('id', $soon)->value('subject_ref');
        DB::table('contact_suppressions')->insert(['organization_id' => $org->id, 'subject_ref' => $subject, 'source' => 'operator', 'recorded_at' => now()]);
        $this->assertNotContains($soon, $seen(), 'a suppressed number is never offered');

        // Calltime Block: outside the campaign hours the callback cannot be dialed (Force Dial lifts it for USERONLY ones).
        $this->asMember($super);
        $row = collect($this->getJson($base.'/campaigns?per_page=100')->json('data'))->firstWhere('id', $campaign);
        $options = $row['configuration']['options'];
        $hour = (int) now()->format('G');
        $outside = ($hour + 6) % 24;
        $options['vicidial'] += ['callback_list_calltime' => 'ENABLED', 'local_call_time' => date('ga', strtotime($outside.':00')).'-'.date('ga', strtotime((($outside + 1) % 24).':00'))];
        $this->patchJson($base.'/campaigns/'.$campaign, ['expected_revision' => $row['configuration']['revision'], 'options' => $options])->assertOk();
        $this->asMember($ann);
        $item = collect($this->getJson($url)->json('data.items'))->firstWhere('id', $hidden);
        $this->assertFalse($item['can_dial']);
        $this->putJson($url.'/'.$hidden, ['status' => 'LIVE'])->assertStatus(409);
        $this->asMember($super);
        $options['vicidial']['scheduled_callbacks_force_dial'] = 'Y';
        $row = collect($this->getJson($base.'/campaigns?per_page=100')->json('data'))->firstWhere('id', $campaign);
        $this->patchJson($base.'/campaigns/'.$campaign, ['expected_revision' => $row['configuration']['revision'], 'options' => $options])->assertOk();
        $this->asMember($ann);
        $this->putJson($url.'/'.$hidden, ['status' => 'LIVE'])->assertOk();
    }

    public function test_auto_reschedule_local_timezones_and_the_active_limit_override(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id;
        $campaign = $this->callbackCampaign($org->id, ['scheduled_callbacks_auto_reschedule' => 'DAY_2', 'scheduled_callbacks_timezones_container' => 'TIMEZONES_CANADA',
            'callback_active_limit' => '1', 'callback_active_limit_override' => 'Y']);
        $this->lead($org->id, '3055550401', 'Rita');
        $this->lead($org->id, '3055550402', 'Omar');
        $ann = $this->agent($org->id, $campaign, 'Ann');
        $service = app(\App\Modules\Agents\AgentCallbacks::class);
        $when = \Carbon\CarbonImmutable::now()->subHour();
        $url = $base.'/softphone/callbacks';

        // Local Timezones: only the zones of the container are accepted.
        $this->asMember($ann);
        $zones = $this->getJson($url)->json('data.settings.timezones');
        $this->assertContains('America/Toronto', $zones);
        $this->assertNotContains('Australia/Sydney', $zones);
        $at = now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z');
        $this->postJson($url, ['number' => '3055550401', 'scheduled_at' => $at, 'comments' => null, 'user_only' => false, 'timezone' => 'Australia/Sydney'])->assertStatus(422);
        $made = $this->postJson($url, ['number' => '3055550401', 'scheduled_at' => $at, 'comments' => null, 'user_only' => false, 'timezone' => 'America/Toronto'])
            ->assertCreated()->assertJsonPath('data.timezone', 'America/Toronto')->json('data.id');

        // Auto Reschedule: an ANYONE callback whose call was not answered by a human is set again DAY_2 later; an answered one is done.
        DB::table('requested_callbacks')->where('id', $made)->update(['requested_at' => $when, 'status' => 'LIVE']);
        $service->finishFor($ann, $org->id, '3055550401', false);
        $again = DB::table('requested_callbacks')->where('id', $made)->first();
        $this->assertSame('ACTIVE', $again->status);
        $this->assertEqualsWithDelta($when->addDays(2)->getTimestamp(), \Carbon\CarbonImmutable::parse($again->requested_at)->getTimestamp(), 5);
        DB::table('requested_callbacks')->where('id', $made)->update(['status' => 'LIVE', 'agent_id' => $ann->id]);
        $service->finishFor($ann, $org->id, '3055550401', true);
        $this->assertSame('DONE', DB::table('requested_callbacks')->where('id', $made)->value('status'));

        // Active Limit 1 for USERONLY callbacks; the user's Custom 3 number (override on) raises it.
        $this->postJson($url, ['number' => '3055550401', 'scheduled_at' => $at, 'comments' => null, 'user_only' => true, 'timezone' => 'America/Toronto'])->assertCreated();
        $this->postJson($url, ['number' => '3055550402', 'scheduled_at' => $at, 'comments' => null, 'user_only' => true, 'timezone' => 'America/Toronto'])->assertStatus(422);
        $this->asMember($super);
        $this->putJson('/api/v1/identity/users/'.$ann->id.'/settings', ['vicidial' => ['custom_three' => '3']])->assertOk();
        $this->asMember($ann);
        $this->postJson($url, ['number' => '3055550402', 'scheduled_at' => $at, 'comments' => null, 'user_only' => true, 'timezone' => 'America/Toronto'])->assertCreated();
    }

    public function test_agent_only_callbacks_default_to_off_as_in_vicidial(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $campaign = $this->callbackCampaign($org->id, []);
        $this->lead($org->id, '3055550501', 'Eve');
        $id = $this->postJson('/api/v1/identity/users', ['name' => 'Plain', 'email' => 'plain.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678',
            'role' => 'agent', 'organization_id' => $org->id])->assertCreated()->json('data.id');
        $this->putJson('/api/v1/organizations/'.$org->id.'/campaign-assignments/'.$id, ['campaign_ids' => [$campaign]])->assertOk();
        $this->asMember(User::find($id));
        $url = '/api/v1/organizations/'.$org->id.'/softphone/callbacks';
        $at = now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z');
        $this->getJson($url)->assertJsonPath('data.settings.agent_only_allowed', false);
        $this->postJson($url, ['number' => '3055550501', 'scheduled_at' => $at, 'comments' => null, 'user_only' => true])->assertStatus(422);
        $this->postJson($url, ['number' => '3055550501', 'scheduled_at' => $at, 'comments' => null, 'user_only' => false])->assertCreated();
    }
}
