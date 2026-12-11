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
        $this->postJson($url, ['number' => '3055550103', 'scheduled_at' => $when('+1 hour'), 'comments' => null, 'user_only' => false])->assertStatus(422);  // active limit 2

        // Bob sees only the callback made for anyone; user-only ones stay private until they are long overdue.
        $this->asMember($bob);
        $this->assertSame([$anyone], array_column($this->getJson($url)->json('data.items'), 'id'));
        DB::table('requested_callbacks')->where('id', $mine)->update(['requested_at' => now()->subMinutes(45)]);
        $this->assertEqualsCanonicalizing([$mine, $anyone], array_column($this->getJson($url)->json('data.items'), 'id'), 'overdue user-only moves to anyone');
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
        $this->postJson($url, ['number' => '3055550104', 'scheduled_at' => $when('+1 hour'), 'comments' => null, 'user_only' => true])->assertStatus(422);
        $this->asMember($super);
        $this->putJson('/api/v1/identity/users/'.$ann->id.'/settings', ['vicidial' => ['scheduled_callbacks' => '0']])->assertOk();
        $this->asMember($ann);
        $this->postJson($url, ['number' => '3055550104', 'scheduled_at' => $when('+1 hour'), 'comments' => null, 'user_only' => false])->assertStatus(422);
    }
}
