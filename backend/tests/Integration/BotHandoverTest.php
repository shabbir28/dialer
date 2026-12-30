<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Provider\CallProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BotHandoverTest extends WorkspaceTestCase
{
    private int $org;
    private int $campaign;
    private int $bot;
    private string $token;
    /** @var list<array<string, mixed>> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        [$super, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($super);
        $this->campaign = $this->postJson('/api/v1/organizations/'.$this->org.'/campaigns', ['code' => 'H'.Str::upper(Str::random(5)), 'name' => 'Hand over', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $this->bot = $this->postJson('/api/v1/organizations/'.$this->org.'/bots', ['name' => 'Voice bot', 'ip' => '127.0.0.1', 'did' => '4425550100', 'campaign_id' => $this->campaign, 'active' => true])->assertCreated()->assertJsonPath('data.has_token', false)->json('data.id');
        $this->token = $this->postJson('/api/v1/organizations/'.$this->org.'/bots/'.$this->bot.'/token')->assertCreated()->json('data.token');
        $sent = &$this->sent;
        $this->app->bind(CallProvider::class, function () use (&$sent) { return new class($sent) implements CallProvider {
            public function __construct(private array &$sent) {}
            public function supports(string $operation): bool { return true; }
            public function perform(int $organizationId, string $operation, array $parameters): array
            {
                $this->sent[] = ['organization' => $organizationId, 'operation' => $operation] + $parameters;
                return ['mode' => 'live', 'dispatched' => true, 'provider_ref' => 'handover-test'];
            }
        };
        });
    }

    private function liveCall(string $number, string $leg = 'PJSIP/connectivo-0000abcd'): void
    {
        $id = DB::table('call_records')->insertGetId(['organization_id' => $this->org, 'correlation_id' => 'c-'.Str::random(10), 'state' => 'active', 'started_at' => now(), 'last_event_at' => now(), 'customer_number' => $number]);
        DB::table('call_legs')->insert(['call_id' => $id, 'leg_ref' => $leg, 'state' => 'up', 'started_at' => now(), 'answered_at' => now()]);
        DB::table('call_legs')->insert(['call_id' => $id, 'leg_ref' => 'PJSIP/bot-voice-0000dcba', 'state' => 'up', 'started_at' => now(), 'answered_at' => now()]);
    }

    private function handover(array $body = ['number' => '+1 (415) 555-0123'], ?string $token = null, string $ip = '127.0.0.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->withHeader('Authorization', 'Bearer '.($token ?? $this->token))->postJson('/api/v1/bot-handover', $body);
    }

    public function test_the_bots_signal_moves_the_customer_from_the_bot_to_the_workspace_queue(): void
    {
        $this->liveCall('14155550123');
        $this->handover()->assertOk()->assertJsonPath('data.handed_over', true)->assertJsonPath('data.queue', 'org'.$this->org.'support');
        self::assertCount(1, $this->sent);
        self::assertSame('queue-transfer', $this->sent[0]['operation']);
        self::assertSame('PJSIP/connectivo-0000abcd', $this->sent[0]['channel'], 'the customer leg is moved, never the bot leg');
        self::assertSame('org'.$this->org.'support', $this->sent[0]['queue']);
        $this->getJson('/api/v1/organizations/'.$this->org.'/bots')->assertJsonPath('data.bots.0.has_token', true);
        $this->assertDatabaseHas('bot_handovers', ['organization_id' => $this->org, 'bot_id' => $this->bot, 'bot_name' => 'Voice bot', 'customer_tail' => '4155550123']);
    }

    public function test_an_auto_dialed_customer_is_handed_to_the_queue_of_their_own_campaign(): void
    {
        $campaign = DB::table('campaigns')->insertGetId(['organization_id' => $this->org, 'code' => 'BOTCAMP', 'name' => 'Bot campaign', 'kind' => 'outreach', 'provider_key' => 'botcamp', 'current_version' => 0]);
        $group = DB::table('campaigns')->insertGetId(['organization_id' => $this->org, 'code' => 'BOTGRP', 'name' => 'Bot group', 'kind' => 'outreach', 'provider_key' => 'botgrp', 'current_version' => 0, 'parent_id' => $campaign]);
        DB::table('auto_dial_attempts')->insert(['organization_id' => $this->org, 'campaign_id' => $group, 'number' => '14155550123', 'outcome' => 'answered', 'ring_seconds' => 28, 'created_at' => now()->subMinute()]);
        $this->liveCall('14155550123');
        $this->handover()->assertOk()->assertJsonPath('data.queue', 'org'.$this->org.'a'.$campaign);
        self::assertSame('org'.$this->org.'a'.$campaign, $this->sent[0]['queue'], 'a group\'s customer waits in its whole campaign\'s queue');
    }

    public function test_the_token_the_address_and_the_bot_switch_are_all_checked(): void
    {
        $this->liveCall('14155550123');
        $this->handover(token: 'bot_wrong')->assertUnauthorized();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->postJson('/api/v1/bot-handover', ['number' => '14155550123'])->assertUnauthorized();
        $this->handover(ip: '203.0.113.9')->assertForbidden();
        DB::table('voice_bots')->update(['active' => false]);
        $this->handover()->assertStatus(409);
        DB::table('voice_bots')->update(['active' => true]);
        self::assertSame([], $this->sent, 'nothing reaches the call server unless every check passes');
        // A new token replaces the old one.
        $new = $this->postJson('/api/v1/organizations/'.$this->org.'/bots/'.$this->bot.'/token')->assertCreated()->json('data.token');
        $this->handover()->assertUnauthorized();
        $this->handover(token: $new)->assertOk();
    }

    public function test_an_address_range_is_accepted_and_only_valid_numbers_with_a_live_call_are_handed_over(): void
    {
        DB::table('voice_bots')->update(['ip' => '10.0.0.0/8']);
        $this->liveCall('14155550123');
        $this->handover(ip: '10.20.30.40')->assertOk();
        $this->handover(['number' => 'abc'])->assertUnprocessable();
        $this->handover(['number' => '14155550123', 'channel' => 'PJSIP/anything-00000000'])->assertUnprocessable();
        $this->handover(['number' => '12125550000'], ip: '10.1.1.1')->assertNotFound();
        self::assertCount(1, $this->sent);
    }

    public function test_a_call_of_another_workspace_is_never_moved(): void
    {
        [, $other] = $this->member();
        $id = DB::table('call_records')->insertGetId(['organization_id' => $other->id, 'correlation_id' => 'o-'.Str::random(10), 'state' => 'active', 'started_at' => now(), 'last_event_at' => now(), 'customer_number' => '14155550123']);
        DB::table('call_legs')->insert(['call_id' => $id, 'leg_ref' => 'PJSIP/connectivo-0000beef', 'state' => 'up', 'started_at' => now(), 'answered_at' => now()]);
        $this->handover()->assertNotFound();
        self::assertSame([], $this->sent);
    }

    public function test_monitoring_shows_the_customer_and_the_bot_that_sent_the_call_to_the_agent(): void
    {
        $this->liveCall('14155550123');
        $this->handover()->assertOk();
        $user = \App\Modules\Identity\User::create(['email' => Str::uuid().'@example.test', 'name' => 'Agent One', 'password' => Str::random(36), 'platform_role' => 'agent'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $this->org, 'user_id' => $user->id, 'role' => 'viewer', 'agent_paused' => false, 'agent_status_at' => now()->subSeconds(30),
            'agent_call_state' => 'connected', 'agent_call_seen_at' => now(), 'agent_call_state_at' => now()->subSeconds(20)]);
        DB::table('campaign_assignments')->insert(['organization_id' => $this->org, 'user_id' => $user->id, 'campaign_id' => $this->campaign, 'created_at' => now()]);
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        DB::table('configuration_records')->insert(['organization_id' => $this->org, 'kind' => 'extension-profiles', 'name' => 'Line 1004', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            'fields' => json_encode(['assigned_user_id' => $user->id, 'softphone' => 'Yes', 'status' => 'Active', 'number' => '1004', 'asset_code' => 'EP1004'])]);
        // The agent's own leg joins the customer's call.
        $call = DB::table('call_records')->where('organization_id', $this->org)->value('id');
        DB::table('call_legs')->insert(['call_id' => $call, 'leg_ref' => 'PJSIP/1004-0000feed', 'state' => 'up', 'started_at' => now(), 'answered_at' => now()]);

        $row = collect($this->getJson('/api/v1/organizations/'.$this->org.'/monitoring/realtime')->assertOk()->json('data.agents'))->firstWhere('user', 'Agent One');
        self::assertSame('INCALL', $row['status']);
        self::assertSame('Voice bot', $row['bot']);
        self::assertSame('••••0123', $row['customer']);
    }
}
