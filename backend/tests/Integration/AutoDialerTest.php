<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\CallControl\OriginateGuard;
use App\Modules\Campaigns\CampaignSettings;
use App\Modules\Dialing\AutoDialer;
use App\Modules\Dialing\DialHopper;
use App\Modules\Identity\User;
use App\Modules\Provider\CallProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AutoDialerTest extends WorkspaceTestCase
{
    private const LAB = '+12092592594';

    private int $org;
    private int $campaign;
    private int $list;
    private User $agent;
    private User $super;
    /** @var list<array<string, mixed>> */
    private array $dialed = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['dialer.auto_dial.enabled' => true, 'dialer.auto_dial.any_number' => false, 'dialer.call_provider' => 'asterisk', 'dialer.lab_destinations' => [self::LAB]]);
        [$super, $organization] = $this->member();
        $this->org = $organization->id;
        $this->super = $super;
        $this->asMember($super);
        $this->campaign = $this->postJson('/api/v1/organizations/'.$this->org.'/campaigns', ['code' => 'A'.Str::upper(Str::random(5)), 'name' => 'Auto', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $id = $this->postJson('/api/v1/identity/users', ['name' => 'Dialer agent', 'email' => 'auto.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678',
            'role' => 'agent', 'organization_id' => $this->org])->assertCreated()->json('data.id');
        $this->putJson('/api/v1/organizations/'.$this->org.'/campaign-assignments/'.$id, ['campaign_ids' => [$this->campaign]])->assertOk();
        $this->agent = User::find($id);
        DB::table('configuration_records')->insert(['organization_id' => $this->org, 'kind' => 'extension-profiles', 'name' => 'Line 1001', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            'fields' => json_encode(['assigned_user_id' => $id, 'softphone' => 'Yes', 'status' => 'Active', 'number' => '1001', 'asset_code' => 'EP1001'])]);
        DB::table('carrier_assets')->insert(['organization_id' => $this->org, 'code' => 'EP1001', 'kind' => 'endpoint', 'name' => 'Line 1001']);
        $this->list = DB::table('lead_lists')->insertGetId(['organization_id' => $this->org, 'name' => 'Upload', 'fields' => '[]']);
        DB::table('configuration_records')->insert(['organization_id' => $this->org, 'kind' => 'list-preferences', 'name' => (string) $this->list, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            'fields' => json_encode(['campaign_id' => $this->campaign, 'active' => true])]);
        // As in VICIdial, a campaign dials by itself only with a Dial Method that dials: one line per agent unless a test says more.
        // A hopper big enough for every test's leads (the hopper level has its own test).
        $this->campaignVicidial(['dial_method' => 'RATIO', 'auto_dial_level' => '1', 'local_call_time' => '24hours', 'hopper_level' => '100']);
    }

    private function online(string $mode, bool $paused = false): void
    {
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $this->agent->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        DB::table('organization_memberships')->where('organization_id', $this->org)->where('user_id', $this->agent->id)
            ->update(['agent_mode' => $mode, 'agent_mode_seen_at' => now(), 'agent_paused' => $paused]);
    }

    private function lead(string $phone): int
    {
        $subject = 'sub_'.Str::lower(Str::random(8));
        $id = DB::table('lead_records')->insertGetId(['organization_id' => $this->org, 'list_id' => $this->list, 'subject_ref' => $subject,
            'attributes' => json_encode(['phone_number' => $phone]), 'provenance' => 'lab']);
        DB::table('consent_records')->insert(['organization_id' => $this->org, 'subject_ref' => $subject, 'scope' => 'outbound', 'source' => 'lab', 'evidence_ref' => 'ev_'.Str::random(6),
            'granted_at' => now()->subHour(), 'expires_at' => now()->addDay(), 'retention_review_at' => now()->addDay()]);

        return $id;
    }

    private function dialer(): AutoDialer
    {
        $calls = &$this->dialed;
        $provider = new class($calls) implements CallProvider {
            public function __construct(private array &$calls) {}
            public function supports(string $operation): bool { return true; }
            public function perform(int $organizationId, string $operation, array $parameters): array
            {
                $this->calls[] = ['organization' => $organizationId, 'operation' => $operation] + $parameters;
                return ['mode' => 'live', 'dispatched' => true, 'provider_ref' => 'dialer-test-'.count($this->calls)];
            }
        };

        return new AutoDialer($provider, app(OriginateGuard::class), app(CampaignSettings::class));
    }

    public function test_an_active_agent_gets_one_call_at_a_time_and_only_lab_numbers_are_dialed(): void
    {
        $this->online('active');
        $this->lead('+14155550100');
        $lead = $this->lead(self::LAB);
        $dialer = $this->dialer();

        self::assertCount(1, $dialer->tick());
        self::assertSame('auto-dial', $this->dialed[0]['operation']);
        self::assertSame('12092592594', $this->dialed[0]['destination']);
        $this->assertDatabaseHas('auto_dial_attempts', ['lead_record_id' => $lead, 'outcome' => 'placed']);
        // One agent, one call in flight: nothing more is dialed until it is picked up or gives up.
        self::assertCount(0, $dialer->tick());
        self::assertCount(1, $this->dialed);
        // A lead is not called again within the hour.
        DB::table('auto_dial_attempts')->update(['created_at' => now()->subMinutes(5)]);
        self::assertCount(0, $dialer->tick());
    }


    private function realLead(string $phone): int
    {
        // A real customer number: a lead record with no consent record of its own.
        return DB::table('lead_records')->insertGetId(['organization_id' => $this->org, 'list_id' => $this->list, 'subject_ref' => 'sub_'.Str::lower(Str::random(8)),
            'attributes' => json_encode(['phone_number' => $phone, 'state' => 'State']), 'provenance' => 'authorized-import']);
    }

    public function test_with_the_consent_gate_off_a_lead_without_consent_is_dialed_but_do_not_call_still_applies(): void
    {
        config(['dialer.auto_dial.any_number' => true]);   // dialer.consent_evidence_required is off by default (owner decision)
        $this->online('active');
        $this->realLead('4155550222');

        self::assertCount(1, $this->dialer()->tick());
        self::assertSame('14155550222', $this->dialed[0]['destination']);

        DB::table('auto_dial_attempts')->delete();
        DB::table('dnc_numbers')->insert(['organization_id' => $this->org, 'campaign_id' => null, 'phone' => '14155550222', 'added_by' => $this->agent->id, 'created_at' => now()]);
        $before = count($this->dialed);
        self::assertCount(0, $this->dialer()->tick());
        self::assertCount($before, $this->dialed);
    }

    public function test_real_numbers_are_dialed_only_after_a_super_admin_attests_the_list_and_do_not_call_still_applies(): void
    {
        config(['dialer.auto_dial.any_number' => true, 'dialer.consent_evidence_required' => true]);
        $this->online('active');
        $lead = $this->realLead('4155550111');
        $url = '/api/v1/organizations/'.$this->org.'/lead-lists/'.$this->list.'/consent';

        // Fail-closed by default: no consent record, no attestation, no call.
        self::assertCount(0, $this->dialer()->tick());
        self::assertSame([], $this->dialed);
        // Only a Super Admin can attest, and the evidence reference is required.
        $this->putJson($url, ['attested' => true])->assertUnprocessable();
        $this->putJson($url, ['attested' => true, 'evidence' => 'Consent file CF-2026-12, signed web forms'])->assertOk()->assertJsonPath('data.attested', true);
        $this->asMember($this->agent);
        $this->putJson($url, ['attested' => false])->assertForbidden();
        $this->asMember($this->super);

        // Refused attempts do not use up the lead's call attempts.
        DB::table('auto_dial_attempts')->where('lead_record_id', $lead)->delete();
        DB::table('auto_dial_attempts')->insert(array_fill(0, 3, ['organization_id' => $this->org, 'campaign_id' => $this->campaign, 'lead_record_id' => $lead, 'number' => '14155550111', 'outcome' => 'refused', 'created_at' => now()->subDay()]));
        self::assertCount(1, $this->dialer()->tick());
        self::assertSame('14155550111', $this->dialed[0]['destination']);
        self::assertSame(37, $this->dialed[0]['ring_seconds']);

        // Do Not Call beats the attestation.
        DB::table('auto_dial_attempts')->where('outcome', 'placed')->delete();
        DB::table('dnc_numbers')->insert(['organization_id' => $this->org, 'campaign_id' => null, 'phone' => '14155550111', 'added_by' => $this->agent->id, 'created_at' => now()]);
        $before = count($this->dialed);
        self::assertCount(0, $this->dialer()->tick());
        self::assertCount($before, $this->dialed);
        DB::table('dnc_numbers')->delete();

        // Withdrawing the attestation stops the dialing again.
        $this->putJson($url, ['attested' => false])->assertOk()->assertJsonPath('data.attested', false);
        DB::table('auto_dial_attempts')->where('outcome', 'placed')->delete();
        self::assertCount(0, $this->dialer()->tick());
    }

    public function test_calls_are_placed_only_while_an_active_unpaused_agent_is_there_and_a_busy_agent_counts(): void
    {
        $this->lead(self::LAB);
        self::assertCount(0, $this->dialer()->tick(), 'no agent is signed in');
        $this->online('manual', true);
        self::assertCount(0, $this->dialer()->tick(), 'a manual or paused agent works from nothing, so nobody is called');
        DB::table('organization_memberships')->where('organization_id', $this->org)->where('user_id', $this->agent->id)
            ->update(['agent_mode' => 'active', 'agent_mode_seen_at' => now(), 'agent_paused' => false, 'agent_call_state' => 'connected', 'agent_call_seen_at' => now()]);
        self::assertCount(1, $this->dialer()->tick(), 'an agent on a call has the next customer ready for when the call ends');
    }

    public function test_a_number_on_the_do_not_call_list_is_never_dialed(): void
    {
        $this->online('active');
        $lead = $this->lead(self::LAB);
        DB::table('dnc_numbers')->insert(['organization_id' => $this->org, 'campaign_id' => null, 'phone' => '12092592594', 'added_by' => $this->agent->id, 'created_at' => now()]);

        self::assertCount(0, $this->dialer()->tick());
        self::assertSame([], $this->dialed);
        $this->assertDatabaseHas('auto_dial_attempts', ['lead_record_id' => $lead, 'outcome' => 'refused']);
    }

    public function test_switched_off_lists_and_the_global_switch_stop_dialing(): void
    {
        $this->online('active');
        $this->lead(self::LAB);
        DB::table('configuration_records')->where('organization_id', $this->org)->where('kind', 'list-preferences')->update(['fields' => json_encode(['campaign_id' => $this->campaign, 'active' => false])]);
        self::assertCount(0, $this->dialer()->tick());
        DB::table('configuration_records')->where('organization_id', $this->org)->where('kind', 'list-preferences')->update(['fields' => json_encode(['campaign_id' => $this->campaign, 'active' => true])]);
        config(['dialer.auto_dial.enabled' => false]);
        self::assertCount(0, $this->dialer()->tick());
    }

    public function test_the_web_phone_reports_its_mode_with_the_heartbeat(): void
    {
        $this->asMember($this->agent);
        $this->putJson('/api/v1/organizations/'.$this->org.'/softphone/call-state', ['phase' => 'idle', 'mode' => 'active'])->assertOk();
        $this->assertDatabaseHas('organization_memberships', ['organization_id' => $this->org, 'user_id' => $this->agent->id, 'agent_mode' => 'active']);
        $this->putJson('/api/v1/organizations/'.$this->org.'/softphone/call-state', ['phase' => 'idle', 'mode' => 'sideways'])->assertUnprocessable();
    }

    public function test_an_answered_auto_call_waits_in_the_queue_list_until_an_agent_takes_it_or_the_customer_leaves(): void
    {
        $tracker = app(\App\Modules\CallControl\LiveCallTracker::class);
        $join = ['Event' => 'QueueCallerJoin', 'Queue' => 'org'.$this->org.'support', 'Linkedid' => '1765000000.1', 'Channel' => 'PJSIP/connectivo-0000000b', 'CallerIDNum' => '12092592594'];
        $tracker->handle($join);
        $tracker->handle(['Event' => 'QueueCallerJoin', 'Queue' => 'org999999support', 'Linkedid' => '1765000000.2', 'Channel' => 'PJSIP/connectivo-0000000c', 'CallerIDNum' => '1']);
        $this->asMember($this->agent);
        $queue = $this->getJson('/api/v1/organizations/'.$this->org.'/softphone/queue')->assertOk()->assertJsonPath('data.total', 1);
        self::assertStringNotContainsString('2092592594', $queue->getContent());
        // The queue rings the agent and the agent answers: the call leaves the waiting list.
        $tracker->handle(['Event' => 'DialBegin', 'Channel' => 'PJSIP/connectivo-0000000b', 'DestChannel' => 'PJSIP/1001-0000000d', 'Linkedid' => '1765000000.1']);
        $tracker->handle(['Event' => 'DialEnd', 'DestChannel' => 'PJSIP/1001-0000000d', 'Channel' => 'PJSIP/connectivo-0000000b', 'DialStatus' => 'ANSWER', 'Linkedid' => '1765000000.1']);
        $this->getJson('/api/v1/organizations/'.$this->org.'/softphone/queue')->assertJsonPath('data.total', 0);
        // A customer who hangs up while waiting is not left in the list.
        $tracker->handle(['Event' => 'QueueCallerJoin', 'Queue' => 'org'.$this->org.'support', 'Linkedid' => '1765000000.3', 'Channel' => 'PJSIP/connectivo-0000000e', 'CallerIDNum' => '12092592594']);
        $this->getJson('/api/v1/organizations/'.$this->org.'/softphone/queue')->assertJsonPath('data.total', 1);
        $tracker->handle(['Event' => 'Hangup', 'Channel' => 'PJSIP/connectivo-0000000e']);
        $this->getJson('/api/v1/organizations/'.$this->org.'/softphone/queue')->assertJsonPath('data.total', 0);
    }

    public function test_a_caller_waiting_in_a_campaign_queue_shows_in_the_queue_list_of_that_campaigns_agents_only(): void
    {
        $mine = 'org'.$this->org.'c'.$this->campaign;
        app(\App\Modules\CallControl\LiveCallTracker::class)->handle(['Event' => 'QueueCallerJoin', 'Queue' => $mine, 'Linkedid' => '1765000009.1', 'Channel' => 'PJSIP/connectivo-0000009a', 'CallerIDNum' => '12092592594']);
        app(\App\Modules\CallControl\LiveCallTracker::class)->handle(['Event' => 'QueueCallerJoin', 'Queue' => 'org'.$this->org.'c999999', 'Linkedid' => '1765000009.2', 'Channel' => 'PJSIP/connectivo-0000009b', 'CallerIDNum' => '12092592594']);
        $this->asMember($this->agent);
        // The agent is assigned to one campaign: the other campaign's caller is not listed.
        $this->getJson('/api/v1/organizations/'.$this->org.'/softphone/queue')->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.calls.0.queue', $mine);
    }

    public function test_an_agent_takes_a_waiting_call_from_the_queue_list(): void
    {
        $tracker = app(\App\Modules\CallControl\LiveCallTracker::class);
        $tracker->handle(['Event' => 'QueueCallerJoin', 'Queue' => 'org'.$this->org.'support', 'Linkedid' => '1765000001.1', 'Channel' => 'PJSIP/connectivo-0000001a', 'CallerIDNum' => '12092592594']);
        $call = (int) DB::table('call_records')->where('organization_id', $this->org)->value('id');
        $moved = [];
        $this->app->instance(CallProvider::class, new class($moved) implements CallProvider {
            public function __construct(private array &$moved) {}
            public function supports(string $operation): bool { return true; }
            public function perform(int $organizationId, string $operation, array $parameters): array
            {
                $this->moved[] = [$operation, $parameters];
                return ['mode' => 'live', 'dispatched' => true, 'provider_ref' => 'taken'];
            }
        });
        $this->asMember($this->agent);
        $url = '/api/v1/organizations/'.$this->org.'/softphone/queue/'.$call.'/take';
        // The queue is ringing this agent's extension for the very same call: ringing is not busy, so Answer still works.
        DB::table('call_legs')->insert(['call_id' => $call, 'leg_ref' => 'PJSIP/1001-0000001b', 'state' => 'active', 'started_at' => now(), 'answered_at' => null]);
        $this->postJson($url)->assertOk()->assertJsonPath('data.dispatched', true);
        $moved = [];
        // Another call that the agent has answered and is still on does make the agent busy.
        $other = DB::table('call_records')->insertGetId(['organization_id' => $this->org, 'correlation_id' => 'busy-1', 'state' => 'active', 'direction' => 'outbound', 'started_at' => now()->subMinute(), 'last_event_at' => now(), 'leg_count' => 1, 'has_gaps' => false]);
        DB::table('call_legs')->insert(['call_id' => $other, 'leg_ref' => 'PJSIP/1001-0000001c', 'state' => 'active', 'started_at' => now()->subMinute(), 'answered_at' => now()->subMinute()]);
        $this->postJson($url)->assertStatus(409);
        DB::table('call_legs')->where('call_id', $other)->delete();
        DB::table('call_legs')->where('leg_ref', 'PJSIP/1001-0000001b')->delete();
        $this->postJson($url)->assertOk()->assertJsonPath('data.dispatched', true);
        self::assertSame([['transfer', ['channel' => 'PJSIP/connectivo-0000001a', 'extension' => '1001']]], $moved);
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'softphone.queue.taken', 'resource_id' => (string) $call]);
        // Agents who are free together reach for the same call: once another agent has claimed it, it is no longer available.
        \Illuminate\Support\Facades\Cache::put('softphone-queue-take:'.$call, $this->agent->id + 1000, 20);
        $this->postJson($url)->assertStatus(409);
        \Illuminate\Support\Facades\Cache::forget('softphone-queue-take:'.$call);
        // A call that is not waiting, or belongs to another workspace, cannot be taken.
        $this->postJson('/api/v1/organizations/'.$this->org.'/softphone/queue/999999999/take')->assertStatus(409);
        DB::table('users')->where('id', $this->agent->id)->update(['receives_queue_calls' => false]);
        $this->asMember(User::find($this->agent->id));
        $this->postJson($url)->assertForbidden();
    }

    public function test_an_agent_hangs_up_a_waiting_call_from_the_queue_list(): void
    {
        app(\App\Modules\CallControl\LiveCallTracker::class)->handle(['Event' => 'QueueCallerJoin', 'Queue' => 'org'.$this->org.'support', 'Linkedid' => '1765000011.1', 'Channel' => 'PJSIP/connectivo-0000003a', 'CallerIDNum' => '12092592594']);
        $call = (int) DB::table('call_records')->where('organization_id', $this->org)->value('id');
        $sent = [];
        $this->app->instance(CallProvider::class, new class($sent) implements CallProvider {
            public function __construct(private array &$sent) {}
            public function supports(string $operation): bool { return true; }
            public function perform(int $organizationId, string $operation, array $parameters): array
            {
                $this->sent[] = [$operation, $parameters];
                return ['mode' => 'live', 'dispatched' => true, 'provider_ref' => 'dropped'];
            }
        });
        $this->asMember($this->agent);
        $url = '/api/v1/organizations/'.$this->org.'/softphone/queue/'.$call.'/hangup';
        $this->postJson($url)->assertOk()->assertJsonPath('data.dispatched', true);
        self::assertSame([['queue-hangup', ['channel' => 'PJSIP/connectivo-0000003a']]], $sent);
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'softphone.queue.hung_up', 'resource_id' => (string) $call]);
        $this->postJson('/api/v1/organizations/'.$this->org.'/softphone/queue/999999999/hangup')->assertStatus(409);
        DB::table('users')->where('id', $this->agent->id)->update(['receives_queue_calls' => false]);
        $this->asMember(User::find($this->agent->id));
        $this->postJson($url)->assertForbidden();
    }

    public function test_the_extension_answer_tells_the_browser_when_a_queue_call_is_waiting(): void
    {
        $this->asMember($this->agent);
        $path = '/api/v1/organizations/'.$this->org.'/softphone/extension';
        $this->getJson($path)->assertOk()->assertJsonPath('data.queue_call', false);
        app(\App\Modules\CallControl\LiveCallTracker::class)->handle(['Event' => 'QueueCallerJoin', 'Queue' => 'org'.$this->org.'support', 'Linkedid' => '1765000002.1', 'Channel' => 'PJSIP/connectivo-0000002a', 'CallerIDNum' => '12092592594']);
        $this->getJson($path)->assertOk()->assertJsonPath('data.queue_call', true);
        DB::table('organization_memberships')->where('organization_id', $this->org)->where('user_id', $this->agent->id)->update(['agent_paused' => true]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.queue_call', false);
    }

    public function test_a_super_admin_is_never_offered_a_queue_call(): void
    {
        [$super, $org] = $this->member();
        app(\App\Modules\CallControl\LiveCallTracker::class)->handle(['Event' => 'QueueCallerJoin', 'Queue' => 'org'.$org->id.'support', 'Linkedid' => '1765000003.1', 'Channel' => 'PJSIP/connectivo-0000003a', 'CallerIDNum' => '12092592594']);
        $call = (int) DB::table('call_records')->where('organization_id', $org->id)->value('id');
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id.'/softphone/';
        $this->getJson($base.'extension')->assertOk()->assertJsonPath('data.queue_call', false);
        $this->getJson($base.'queue')->assertOk()->assertJsonPath('data.receives', false)->assertJsonCount(0, 'data.calls');
        $this->postJson($base.'queue/'.$call.'/take')->assertForbidden();
    }

    public function test_a_list_is_dialed_from_the_top_or_in_random_order_as_chosen(): void
    {
        $numbers = array_map(fn (int $n): string => '+14155550'.$n, range(101, 110));
        config(['dialer.lab_destinations' => $numbers]);
        $this->online('active');
        $first = $this->lead($numbers[0]);
        foreach (array_slice($numbers, 1) as $number) {
            $this->lead($number);
        }
        // Top to bottom is the default: the first uploaded lead is called first.
        self::assertSame([$this->org => [$this->campaign => $first]], [$this->org => [$this->campaign => $this->dialer()->tick()[0]['lead']]]);

        $this->asMember(User::find(DB::table('organization_memberships')->where('organization_id', $this->org)->where('role', 'owner')->value('user_id')));
        $url = '/api/v1/organizations/'.$this->org.'/lead-lists/'.$this->list.'/dial-order';
        $this->putJson($url, ['order' => 'sideways'])->assertUnprocessable();
        $this->putJson($url, ['order' => 'random'])->assertOk()->assertJsonPath('data.order', 'random');
        $summary = collect($this->getJson('/api/v1/organizations/'.$this->org.'/lead-lists')->assertOk()->json('data'))->firstWhere('id', $this->list);
        self::assertSame('random', $summary['summary']['dial_order']);
        // Random order still dials one eligible lead at a time.
        DB::table('auto_dial_attempts')->delete();
        self::assertCount(1, $this->dialer()->tick());
        $this->putJson($url, ['order' => 'top'])->assertOk();
    }

    public function test_the_dialing_screen_lists_what_the_auto_dialer_did_with_masked_numbers(): void
    {
        $lead = DB::table('lead_records')->insertGetId(['organization_id' => $this->org, 'list_id' => $this->list, 'subject_ref' => 'fixture:att', 'attributes' => json_encode(['phone_number' => '+15550100777']), 'provenance' => 'authorized-import']);
        DB::table('auto_dial_attempts')->insert(['organization_id' => $this->org, 'campaign_id' => $this->campaign, 'lead_record_id' => $lead, 'number' => '15550100777', 'provider_ref' => 'x', 'outcome' => 'answered', 'created_at' => now()]);
        $rows = $this->getJson('/api/v1/organizations/'.$this->org.'/dialing/attempts')->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame('••••0777', $rows[0]['number']);
        $this->assertSame('answered', $rows[0]['outcome']);
        $this->assertSame('Auto', $rows[0]['campaign']);
    }

    private function settings(array $values): void
    {
        DB::table('campaign_dialer_settings')->updateOrInsert(['organization_id' => $this->org, 'campaign_id' => $this->campaign],
            $values + ['dial_level' => 1, 'dial_timeout' => 37, 'time_zones' => '[]', 'states' => '[]', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function attest(): void
    {
        $this->putJson('/api/v1/organizations/'.$this->org.'/lead-lists/'.$this->list.'/consent', ['attested' => true, 'evidence' => 'Consent file CF-2026-12'])->assertOk();
    }

    public function test_the_dial_level_sets_how_many_calls_ring_together_and_the_dial_timeout_is_used(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        foreach (range(101, 114) as $n) {
            $this->realLead('41555501'.$n % 100 < 10 ? '415555010'.($n % 100) : '4155550'.$n);
        }
        $this->settings(['dial_timeout' => 25]);
        $dialer = $this->dialer();
        for ($i = 0; $i < 14; $i++) {
            $dialer->tick();
        }
        self::assertCount(1, $this->dialed, 'one agent at Auto Dial Level 1: one line');
        self::assertSame(25, $this->dialed[0]['ring_seconds']);
        $this->assertDatabaseHas('auto_dial_attempts', ['organization_id' => $this->org, 'ring_seconds' => 25, 'outcome' => 'placed']);
        // A higher Auto Dial Level lets more ring together.
        $this->campaignVicidial(['auto_dial_level' => '15']);
        for ($i = 0; $i < 14; $i++) {
            $dialer->tick();
        }
        self::assertCount(14, $this->dialed, 'level 15 is fifteen lines for the one agent: here all 14 leads ring');
    }

    public function test_calls_that_ring_out_are_closed_as_no_answer_and_free_the_hopper(): void
    {
        $this->online('active');
        $lead = $this->lead(self::LAB);
        $this->settings([]);
        $dialer = $this->dialer();
        self::assertCount(1, $dialer->tick());
        DB::table('auto_dial_attempts')->update(['created_at' => now()->subMinutes(5)]);
        $dialer->tick();
        $this->assertDatabaseHas('auto_dial_attempts', ['lead_record_id' => $lead, 'outcome' => 'no_answer']);
    }

    public function test_a_call_rings_exactly_the_dial_timeout_and_then_the_next_number_takes_its_place(): void
    {
        $this->online('active');
        $first = $this->lead(self::LAB);
        $this->settings(['dial_timeout' => 36]);
        $dialer = $this->dialer();
        self::assertCount(1, $dialer->tick());
        self::assertSame(36, $this->dialed[0]['ring_seconds']);
        // The database's now() is the start of the test's transaction, so the times are set from it, not from the clock.
        DB::statement("update auto_dial_attempts set created_at = now() - interval '35 seconds'");
        $dialer->tick();
        $this->assertDatabaseHas('auto_dial_attempts', ['lead_record_id' => $first, 'outcome' => 'placed']);
        DB::statement("update auto_dial_attempts set created_at = now() - interval '37 seconds'");
        $dialer->tick();
        $this->assertDatabaseHas('auto_dial_attempts', ['lead_record_id' => $first, 'outcome' => 'no_answer']);
    }


    public function test_a_manual_campaign_dials_nothing_and_ratio_fifteen_fills_fifteen_lines_in_one_round(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        foreach (range(10, 24) as $n) {
            $this->realLead('41555501'.$n);
        }
        $this->campaignVicidial(['dial_method' => 'MANUAL']);
        $this->dialer()->tick();
        self::assertCount(0, $this->dialed, 'MANUAL: agents dial, the dialer does not');
        $this->campaignVicidial(['dial_method' => 'RATIO', 'auto_dial_level' => '15']);
        $this->dialer()->tick();
        self::assertCount(15, $this->dialed, 'RATIO at 15 for one agent fills fifteen lines in one round');
        self::assertSame(15, DB::table('auto_dial_attempts')->where('outcome', 'placed')->count());
    }

    public function test_calls_per_round_caps_each_round_until_the_dial_level_is_filled(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        foreach (range(10, 24) as $n) {
            $this->realLead('41555503'.$n);
        }
        $this->campaignVicidial(['auto_dial_level' => '15']);
        $this->settings(['calls_per_round' => 5]);
        $this->dialer()->tick();
        self::assertCount(5, $this->dialed, 'the campaign places at most its five calls per round');
        $this->dialer()->tick();
        $this->dialer()->tick();
        self::assertCount(15, $this->dialed, 'three rounds fill the fifteen lines');
        $this->dialer()->tick();
        self::assertCount(15, $this->dialed, 'never more than the dial level rings together');
    }





    public function test_a_campaign_with_an_active_bot_hands_the_answered_customer_to_the_bot_first(): void
    {
        config(['dialer.bot_dialplan' => true]);
        $this->online('active');
        $this->lead(self::LAB);
        $dialer = $this->dialer();
        DB::table('voice_bots')->insert(['organization_id' => $this->org, 'name' => 'Voice bot', 'ip' => '203.0.113.10', 'did' => '4425550100', 'campaign_id' => $this->campaign, 'active' => false, 'created_at' => now(), 'updated_at' => now()]);
        self::assertCount(1, $dialer->tick());
        self::assertArrayNotHasKey('bot_did', $this->dialed[0], 'a bot that is switched off takes no calls');
        $this->forgetCalls();
        $this->dialed = [];
        DB::table('voice_bots')->update(['active' => true]);
        self::assertCount(1, $dialer->tick());
        self::assertSame('4425550100', $this->dialed[0]['bot_did']);
        self::assertSame('trk-203-0-113-10', $this->dialed[0]['bot_endpoint']);
        // Without the bot dialplan on the call server an answered customer would be dropped: nobody is called at all.
        $this->forgetCalls();
        $this->dialed = [];
        config(['dialer.bot_dialplan' => false]);
        self::assertCount(0, $dialer->tick());
        self::assertSame([], $this->dialed);
    }

    /** Forgets every call made so far, as a list reset does for the lead statuses: the same leads can be dialed again. */
    private function forgetCalls(): void
    {
        DB::table('auto_dial_attempts')->delete();
        DB::table('lead_records')->where('organization_id', $this->org)->update(['dial_status' => 'NEW', 'called_count' => 0, 'last_called_at' => null]);
    }

    private function amd(bool $on): void
    {
        $this->putJson('/api/v1/organizations/'.$this->org.'/dialer-settings/'.$this->campaign, ['dial_level' => 1, 'dial_timeout' => 37, 'time_zones' => [], 'states' => [], 'amd_enabled' => $on])
            ->assertOk()->assertJsonPath('data.amd_enabled', $on);
    }

    public function test_amd_is_on_for_every_campaign_and_the_dialer_stops_asking_for_detection_when_it_is_switched_off(): void
    {
        $this->getJson('/api/v1/organizations/'.$this->org.'/dialer-settings')->assertOk()->assertJsonPath('data.campaigns.0.amd_enabled', true);
        $this->online('active');
        $this->lead(self::LAB);
        $dialer = $this->dialer();
        self::assertCount(1, $dialer->tick());
        self::assertTrue($this->dialed[0]['amd']);

        $this->forgetCalls();
        $this->amd(false);
        self::assertCount(1, $dialer->tick());
        self::assertArrayNotHasKey('amd', $this->dialed[1]);
    }

    public function test_a_machine_gets_the_machine_disposition_without_an_agent_and_shows_in_the_hopper(): void
    {
        $this->online('active');
        $lead = $this->lead(self::LAB);
        $this->dialer()->tick();
        $event = ['Event' => 'UserEvent', 'UserEvent' => 'AmdMachine', 'Queue' => 'org'.$this->org.'support', 'Number' => '12092592594'];
        $tracker = app(\App\Modules\CallControl\LiveCallTracker::class);

        // Other workspaces, other events and numbers nobody dialed change nothing.
        $tracker->handle(['Queue' => 'org999999support'] + $event);
        $tracker->handle(['UserEvent' => 'Other'] + $event);
        $tracker->handle(['Number' => '14155550100'] + $event);
        $this->assertDatabaseHas('auto_dial_attempts', ['lead_record_id' => $lead, 'outcome' => 'placed']);

        // Without a machine disposition of its own the call is called "Answering machine".
        $tracker->handle($event);
        $this->assertDatabaseHas('auto_dial_attempts', ['lead_record_id' => $lead, 'outcome' => 'machine', 'disposition' => 'Answering machine']);
        $hopper = $this->getJson('/api/v1/organizations/'.$this->org.'/dialer-settings/hopper')->assertOk();
        $hopper->assertJsonPath('data.calls.0.status', 'machine')->assertJsonPath('data.calls.0.disposition', 'Answering machine');
        self::assertStringNotContainsString('2092592594', $hopper->getContent());

        // The workspace's own machine disposition (its name and its campaign) is used when there is one.
        DB::table('auto_dial_attempts')->update(['outcome' => 'placed', 'disposition' => null]);
        DB::table('configuration_records')->insert(['organization_id' => $this->org, 'kind' => 'disposition-codes', 'name' => 'Voice mail left', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            'fields' => json_encode(['code' => 'vm', 'category' => 'No contact', 'position' => 2, 'machine' => 'Yes', 'campaign_id' => $this->campaign])]);
        DB::table('configuration_records')->insert(['organization_id' => $this->org, 'kind' => 'disposition-codes', 'name' => 'Other campaign machine', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            'fields' => json_encode(['code' => 'om', 'category' => 'No contact', 'position' => 1, 'machine' => 'Yes', 'campaign_id' => 999999])]);
        $tracker->handle($event);
        $this->assertDatabaseHas('auto_dial_attempts', ['lead_record_id' => $lead, 'outcome' => 'machine', 'disposition' => 'Voice mail left']);
    }

    public function test_a_manual_call_never_asks_for_answering_machine_detection(): void
    {
        config(['dialer.call_provider' => 'mock']);
        $this->online('active');
        $this->asMember($this->super);
        $this->putJson('/api/v1/organizations/'.$this->org.'/amd/campaigns/'.$this->campaign, ['calls' => 'both'])->assertOk();
        $this->asMember($this->agent);
        $this->postJson('/api/v1/organizations/'.$this->org.'/softphone/dial', ['destination' => '+12092592594'])->assertSuccessful();
        $sent = json_decode((string) DB::table('call_control_actions')->where('organization_id', $this->org)->where('operation', 'click-to-call')->orderByDesc('id')->value('parameters'), true);
        self::assertArrayNotHasKey('amd', $sent, 'a manual call is connected at once');
    }

    /** Room for several lines at once: RATIO at level 10 (the dialer always works by the campaign screen, as VICIdial does). */
    private function vicidialRules(bool $on): void
    {
        $this->campaignVicidial(['dial_method' => 'RATIO', 'auto_dial_level' => $on ? '10' : '1', 'local_call_time' => '24hours']);
    }

    public function test_answered_calls_wait_in_the_campaigns_own_queue(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        $this->realLead('4155550410');
        $this->dialer()->tick();
        self::assertSame('org'.$this->org.'a'.$this->campaign, $this->dialed[0]['queue'], 'the campaign\'s own queue: its agents only');
    }

    public function test_an_answered_call_holds_one_of_the_campaigns_lines_until_the_customer_hangs_up_as_in_vicidial(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        foreach (range(10, 15) as $n) {
            $this->realLead('41555505'.$n);
        }
        // One agent at level 2: two lines.
        $this->campaignVicidial(['auto_dial_level' => '2']);
        $this->dialer()->tick();
        self::assertCount(2, $this->dialed);
        $tracker = app(\App\Modules\CallControl\LiveCallTracker::class);
        // The first customer answers (waits for or talks to the agent); another workspace's queue caller is not this campaign's call.
        $tracker->handle(['Event' => 'QueueCallerJoin', 'Queue' => 'org'.$this->org.'a'.$this->campaign, 'Linkedid' => '1765000020.1', 'Channel' => 'PJSIP/connectivo-00000020', 'CallerIDNum' => '14155550510']);
        $tracker->handle(['Event' => 'QueueCallerJoin', 'Queue' => 'org'.$this->org.'support', 'Linkedid' => '1765000020.2', 'Channel' => 'PJSIP/connectivo-00000021', 'CallerIDNum' => '19995550001']);
        // The other rings out: the answered call still holds a line, so one new call goes out (goal 2 less 1 in progress).
        DB::table('auto_dial_attempts')->where('outcome', 'placed')->update(['created_at' => now()->subMinutes(5)]);
        $this->dialer()->tick();
        self::assertCount(3, $this->dialed);
        $this->dialer()->tick();
        self::assertCount(3, $this->dialed, 'one answered and one ringing fill the two lines');
        // The customer hangs up: the line is free again.
        $tracker->handle(['Event' => 'Hangup', 'Channel' => 'PJSIP/connectivo-00000020']);
        self::assertNotNull(DB::table('auto_dial_attempts')->whereRaw("right(number, 10) = '4155550510'")->value('ended_at'));
        $this->dialer()->tick();
        self::assertCount(4, $this->dialed);
    }

    public function test_the_goal_is_rounded_as_vicidials_sprintf_does(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        foreach (range(10, 15) as $n) {
            $this->realLead('41555506'.$n);
        }
        // One agent at 2.5 lines: VICIdial's sprintf("%.0f", 2.5) is 2 (a half goes to the even number).
        $this->campaignVicidial(['auto_dial_level' => '2.5']);
        $this->dialer()->tick();
        self::assertCount(2, $this->dialed);
        // At 1.5 it is 2.
        $this->forgetCalls();
        $this->dialed = [];
        $this->campaignVicidial(['auto_dial_level' => '1.5']);
        $this->dialer()->tick();
        self::assertCount(2, $this->dialed);
    }

    public function test_an_agent_lists_and_auto_answers_only_the_auto_dialer_calls_of_their_own_campaigns(): void
    {
        $tracker = app(\App\Modules\CallControl\LiveCallTracker::class);
        $mine = 'org'.$this->org.'a'.$this->campaign;
        $tracker->handle(['Event' => 'QueueCallerJoin', 'Queue' => 'org'.$this->org.'a999999', 'Linkedid' => '1765000021.1', 'Channel' => 'PJSIP/connectivo-00000030', 'CallerIDNum' => '19995550003']);
        $this->asMember($this->agent);
        $this->getJson('/api/v1/organizations/'.$this->org.'/softphone/queue')->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson('/api/v1/organizations/'.$this->org.'/softphone/extension')->assertOk()->assertJsonPath('data.queue_call', false);
        $tracker->handle(['Event' => 'QueueCallerJoin', 'Queue' => $mine, 'Linkedid' => '1765000021.2', 'Channel' => 'PJSIP/connectivo-00000031', 'CallerIDNum' => '19995550004']);
        $this->getJson('/api/v1/organizations/'.$this->org.'/softphone/queue')->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.calls.0.queue', $mine);
        $this->getJson('/api/v1/organizations/'.$this->org.'/softphone/extension')->assertOk()->assertJsonPath('data.queue_call', true);
    }

    public function test_each_campaigns_own_queue_has_that_campaigns_agents_only(): void
    {
        $queues = tempnam(sys_get_temp_dir(), 'q');
        config(['dialer.softphone.queues_file' => $queues, 'dialer.softphone.did_routes_file' => tempnam(sys_get_temp_dir(), 'r'),
            'dialer.softphone.endpoints_file' => tempnam(sys_get_temp_dir(), 'e'), 'dialer.softphone.secret' => 'synthetic-secret']);
        $other = $this->postJson('/api/v1/organizations/'.$this->org.'/campaigns', ['code' => 'B'.Str::upper(Str::random(5)), 'name' => 'Other', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $group = $this->postJson('/api/v1/organizations/'.$this->org.'/campaigns', ['code' => 'G'.Str::upper(Str::random(5)), 'name' => 'Other group', 'kind' => 'outreach', 'parent_id' => $other])->assertCreated()->json('data.id');
        $second = $this->postJson('/api/v1/identity/users', ['name' => 'Second agent', 'email' => 'auto.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678',
            'role' => 'agent', 'organization_id' => $this->org])->assertCreated()->json('data.id');
        // The second agent sits in a group of the other campaign: a member of the other campaign's queue.
        $this->putJson('/api/v1/organizations/'.$this->org.'/campaign-assignments/'.$second, ['campaign_ids' => [$group]])->assertOk();
        foreach ([[$second, '1002'], [$this->super->id, '1009']] as [$user, $number]) {
            DB::table('configuration_records')->insert(['organization_id' => $this->org, 'kind' => 'extension-profiles', 'name' => 'Line '.$number, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
                'fields' => json_encode(['assigned_user_id' => $user, 'softphone' => 'Yes', 'status' => 'Active', 'number' => $number, 'asset_code' => 'EP'.$number])]);
        }
        DB::table('campaign_assignments')->insertOrIgnore(['organization_id' => $this->org, 'user_id' => $this->super->id, 'campaign_id' => $this->campaign, 'created_at' => now()]);
        app(\App\Modules\Agents\ExtensionRouting::class)->sync();

        $sections = [];
        $current = null;
        foreach (preg_split('/\R/', (string) file_get_contents($queues)) as $line) {
            if (preg_match('/^\[(.+)\]$/', $line, $m) === 1) {
                $current = $m[1];
                $sections[$current] = [];
            } elseif ($current !== null && str_starts_with($line, 'member => ')) {
                $sections[$current][] = substr($line, 10);
            }
        }
        self::assertSame(['PJSIP/1001'], $sections['org'.$this->org.'a'.$this->campaign], 'its own agent only; a super admin is never a member');
        self::assertSame(['PJSIP/1002'], $sections['org'.$this->org.'a'.$other], 'the other campaign\'s agent, through its group');
        self::assertArrayNotHasKey('org'.$this->org.'a'.$group, $sections, 'a group has no queue of its own: it follows its campaign');
        self::assertEqualsCanonicalizing(['PJSIP/1001', 'PJSIP/1002'], $sections['org'.$this->org.'support'], 'the workspace queue is unchanged');
    }

    public function test_next_agent_call_sets_the_campaign_queues_strategy_and_who_rings_first(): void
    {
        $queues = tempnam(sys_get_temp_dir(), 'q');
        config(['dialer.softphone.queues_file' => $queues, 'dialer.softphone.did_routes_file' => tempnam(sys_get_temp_dir(), 'r'),
            'dialer.softphone.endpoints_file' => tempnam(sys_get_temp_dir(), 'e'), 'dialer.softphone.secret' => 'synthetic-secret']);
        $second = $this->postJson('/api/v1/identity/users', ['name' => 'Second agent', 'email' => 'auto.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678',
            'role' => 'agent', 'organization_id' => $this->org])->assertCreated()->json('data.id');
        $this->putJson('/api/v1/organizations/'.$this->org.'/campaign-assignments/'.$second, ['campaign_ids' => [$this->campaign]])->assertOk();
        DB::table('configuration_records')->insert(['organization_id' => $this->org, 'kind' => 'extension-profiles', 'name' => 'Line 1002', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            'fields' => json_encode(['assigned_user_id' => $second, 'softphone' => 'Yes', 'status' => 'Active', 'number' => '1002', 'asset_code' => 'EP1002'])]);
        $queue = 'org'.$this->org.'a'.$this->campaign;
        $section = function () use ($queues, $queue): array {
            app(\App\Modules\Agents\ExtensionRouting::class)->sync();
            preg_match('/^\['.$queue.'\]\R(.*?)(?=^\[|\z)/ms', (string) file_get_contents($queues), $m);

            return array_values(array_filter(preg_split('/\R/', $m[1] ?? ''), fn (string $line): bool => str_starts_with($line, 'strategy=') || str_starts_with($line, 'member => ')));
        };
        $next = app(\App\Modules\Dialing\NextAgentCall::class);
        $members = ['1001' => $this->agent->id, '1002' => $second];

        // A campaign that never chose: VICIdial's default, the agent who has waited longest.
        self::assertSame(['strategy=leastrecent', 'member => PJSIP/1001', 'member => PJSIP/1002'], $section());

        $this->campaignVicidial(['next_agent_call' => 'random']);
        self::assertSame(['strategy=random', 'member => PJSIP/1001', 'member => PJSIP/1002'], $section());

        // Campaign rank (user screen, per campaign): the higher rank rings first; the others wait behind with a higher penalty.
        $this->asMember($this->super);
        $this->putJson('/api/v1/identity/users/'.$second.'/settings', ['campaign_ranks' => [(string) $this->campaign => 7], 'campaign_grades' => [(string) $this->campaign => 9]])->assertOk()
            ->assertJsonPath('data.campaign_grades.'.$this->campaign, 9);
        $this->campaignVicidial(['next_agent_call' => 'campaign_rank_wait_time']);
        self::assertSame(['strategy=leastrecent', 'member => PJSIP/1001,9', 'member => PJSIP/1002,2'], $section());

        // User level: the higher level first (agents are level 1: equal penalties, the order of a higher level shown directly).
        $this->campaignVicidial(['next_agent_call' => 'overall_user_level']);
        self::assertSame(['strategy=random', 'member => PJSIP/1001,8', 'member => PJSIP/1002,8'], $section());
        $this->putJson('/api/v1/identity/users/'.$second.'/settings', ['user_level' => 2])->assertOk();
        self::assertSame([1001 => 8, 1002 => 7], $next->penalties($this->org, $this->campaign, 'overall_user_level', $members));
        $this->putJson('/api/v1/identity/users/'.$second.'/settings', ['user_level' => 1])->assertOk();

        // Fewest calls today in this campaign: penalties follow each call, so the file keeps none and the dialer sets them.
        $this->campaignVicidial(['next_agent_call' => 'fewest_calls']);
        self::assertSame(['strategy=random', 'member => PJSIP/1001', 'member => PJSIP/1002'], $section());
        $attempt = fn (string $extension, \DateTimeInterface $answered): array => ['organization_id' => $this->org, 'campaign_id' => $this->campaign, 'lead_record_id' => null, 'number' => '14155550000',
            'outcome' => 'answered', 'ring_seconds' => 37, 'created_at' => now(), 'agent_answered_at' => $answered, 'agent_extension' => $extension];
        // Times from the start of today, so the test holds just after midnight too.
        $today = now()->startOfDay();
        DB::table('auto_dial_attempts')->insert([$attempt('1001', $today->copy()->addSeconds(2)), $attempt('1001', $today->copy()->addSeconds(3)), $attempt('1002', $today->copy()->addSecond()),
            $attempt('1002', now()->subDays(2))]);
        self::assertSame([1001 => 1, 1002 => 0], $next->penalties($this->org, $this->campaign, 'fewest_calls', $members), 'two calls today against one');
        // Oldest call start: the agent whose last call started longest ago first (1002's last call started before 1001's).
        self::assertSame([1001 => 1, 1002 => 0], $next->penalties($this->org, $this->campaign, 'oldest_call_start', $members));

        // Grade random: a weighted draw, so the grade 9 agent (1002) comes first far more often than the grade 1 agent.
        $first = 0;
        for ($i = 0; $i < 200; $i++) {
            $first += $next->penalties($this->org, $this->campaign, 'campaign_grade_random', $members)[1002] === 0 ? 1 : 0;
        }
        self::assertGreaterThan(150, $first);
        self::assertLessThan(200, $first, 'the grade 1 agent still gets some');
    }

    public function test_the_agent_who_took_an_auto_dialed_customer_is_recorded(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        $lead = $this->realLead('4155551401');
        $this->dialer()->tick();
        DB::table('auto_dial_attempts')->where('lead_record_id', $lead)->update(['outcome' => 'answered']);
        app(\App\Modules\CallControl\LiveCallTracker::class)->handle(['Event' => 'DialEnd', 'Channel' => 'PJSIP/connectivo-00000070', 'DestChannel' => 'PJSIP/1001-00000071',
            'CallerIDNum' => '14155551401', 'DialStatus' => 'ANSWER']);
        $this->assertDatabaseHas('auto_dial_attempts', ['lead_record_id' => $lead, 'agent_extension' => '1001']);
    }

    public function test_a_machine_in_a_campaigns_own_queue_is_recorded_like_one_in_the_workspace_queue(): void
    {
        $this->online('active');
        $lead = $this->lead(self::LAB);
        $this->dialer()->tick();
        $tracker = app(\App\Modules\CallControl\LiveCallTracker::class);
        $event = ['Event' => 'UserEvent', 'UserEvent' => 'AmdMachine', 'Queue' => 'org'.$this->org.'a'.$this->campaign, 'Number' => '12092592594'];
        $tracker->handle(['Queue' => 'org999999a'.$this->campaign] + $event);
        $this->assertDatabaseHas('auto_dial_attempts', ['lead_record_id' => $lead, 'outcome' => 'placed']);
        $tracker->handle($event);
        $this->assertDatabaseHas('auto_dial_attempts', ['lead_record_id' => $lead, 'outcome' => 'machine', 'disposition' => 'Answering machine']);
        // The AMD screen's result of the same call is kept for this workspace and campaign.
        $tracker->handle(['Event' => 'UserEvent', 'UserEvent' => 'AmdResult', 'Kind' => 'auto', 'Queue' => 'org'.$this->org.'a'.$this->campaign, 'Number' => '12092592594', 'Status' => 'MACHINE', 'Cause' => 'LONGGREETING']);
        $this->assertDatabaseHas('amd_results', ['organization_id' => $this->org, 'campaign_id' => $this->campaign, 'status' => 'MACHINE']);
    }

    /** Saves VICIdial settings (and sub-screen tables) on the campaign, as the campaign screen does. */
    private function campaignVicidial(array $settings, array $tables = []): void
    {
        $this->asMember($this->super);
        $base = '/api/v1/organizations/'.$this->org.'/campaigns';
        $row = collect($this->getJson($base.'?per_page=100')->json('data'))->firstWhere('id', $this->campaign);
        $options = $row['configuration']['options'];
        $options['vicidial'] = $settings + ($options['vicidial'] ?? []);
        // Like the campaign screen: the settings the dialer also keeps as its own options are saved there too.
        if (isset($settings['dial_method'])) {
            $options['dial_mode'] = ['MANUAL' => 'Manual', 'INBOUND_MAN' => 'Inbound'][$settings['dial_method']] ?? 'Ratio';
        }
        if (isset($settings['auto_dial_level'])) {
            $options['dial_level'] = (float) $settings['auto_dial_level'];
        }
        if (isset($settings['campaign_cid'])) {
            $options['caller_number'] = $settings['campaign_cid'];
        }
        if (isset($settings['hopper_level'])) {
            $options['hopper_target'] = (int) $settings['hopper_level'];
        }
        if (isset($settings['active'])) {
            $options['requested_status'] = $settings['active'] === 'Y' ? 'Active' : 'Paused';
        }
        if ($tables !== []) {
            $options['vicidial_tables'] = $tables + ($options['vicidial_tables'] ?? []);
        }
        $this->patchJson($base.'/'.$this->campaign, ['expected_revision' => $row['configuration']['revision'], 'options' => $options])->assertOk();
    }

    /** @return list<string> the numbers dialed so far */
    private function dialedNumbers(): array
    {
        return array_map(fn (array $call): string => (string) $call['destination'], $this->dialed);
    }

    private function resetList(): void
    {
        DB::table('configuration_records')->where('organization_id', $this->org)->where('kind', 'list-vicidial')->where('name', (string) $this->list)->delete();
        DB::table('configuration_records')->insert(['organization_id' => $this->org, 'kind' => 'list-vicidial', 'name' => (string) $this->list, 'version' => 1,
            'created_at' => now(), 'updated_at' => now(), 'fields' => json_encode(['reset_at' => now()->toIso8601String()])]);
    }

    public function test_with_vicidial_rules_a_lead_is_dialed_for_a_dial_status_once_until_its_list_is_reset(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        $this->vicidialRules(true);
        $this->campaignVicidial(['dial_statuses' => 'NEW -', 'local_call_time' => '24hours']);
        $this->realLead('4155550601');
        $na = $this->realLead('4155550602');
        $sale = $this->realLead('4155550603');
        DB::table('lead_records')->where('id', $na)->update(['dial_status' => 'NA', 'called_count' => 1, 'last_called_at' => now()->subHour()]);
        DB::table('lead_records')->where('id', $sale)->update(['dial_status' => 'SALE']);

        $this->dialer()->tick();
        self::assertSame(['14155550601'], $this->dialedNumbers(), 'only the NEW lead: NA and SALE are not dial statuses');
        $this->dialer()->tick();
        self::assertCount(1, $this->dialedNumbers(), 'a lead is called once until its list is reset');

        $this->campaignVicidial(['dial_statuses' => 'NEW NA -']);
        $this->dialer()->tick();
        self::assertCount(1, $this->dialedNumbers(), 'NA is dialable now, but that lead was called since the last reset');

        $this->resetList();
        $this->dialer()->tick();
        self::assertSame(['14155550601', '14155550602'], $this->dialedNumbers(), 'after the reset the NA lead is called; SALE never is');
        $this->assertDatabaseHas('lead_records', ['id' => $na, 'called_count' => 2]);
    }

    public function test_lead_recycle_calls_a_status_again_after_its_delay_up_to_its_attempt_maximum(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        $this->vicidialRules(true);
        $this->campaignVicidial(['dial_statuses' => 'NEW -', 'local_call_time' => '24hours'],
            ['recycle' => [['status' => 'B', 'attempt_delay' => '300', 'attempt_maximum' => '1', 'active' => 'Y']]]);
        $busy = $this->realLead('4155550611');
        $soon = $this->realLead('4155550612');
        foreach ([[$busy, 10], [$soon, 2]] as [$lead, $minutes]) {
            DB::table('lead_records')->where('id', $lead)->update(['dial_status' => 'B', 'called_count' => 1, 'last_called_at' => now()->subMinutes($minutes)]);
            DB::table('auto_dial_attempts')->insert(['organization_id' => $this->org, 'campaign_id' => $this->campaign, 'lead_record_id' => $lead,
                'number' => '1415555061'.($lead === $busy ? '1' : '2'), 'outcome' => 'no_answer', 'ring_seconds' => 37, 'created_at' => now()->subMinutes($minutes)]);
        }

        $this->dialer()->tick();
        self::assertSame(['14155550611'], $this->dialedNumbers(), 'B after its 5-minute delay; the other B is too recent');

        // Its one recycle attempt is used: however long it waits, it is not called again until the list is reset.
        DB::table('auto_dial_attempts')->update(['outcome' => 'no_answer', 'created_at' => now()->subMinutes(30)]);
        DB::table('lead_records')->whereIn('id', [$busy, $soon])->update(['dial_status' => 'B', 'last_called_at' => now()->subMinutes(30)]);
        $this->dialer()->tick();
        self::assertSame(['14155550611', '14155550612'], $this->dialedNumbers(), 'the other B now; the first one has used its attempt');
    }

    public function test_call_count_limit_and_list_order_decide_which_lead_comes_next(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        $this->vicidialRules(true);
        $this->settings(['calls_per_round' => 1]);
        $this->campaignVicidial(['dial_statuses' => 'NEW NA -', 'local_call_time' => '24hours', 'lead_order' => 'UP', 'call_count_limit' => '2']);
        $this->realLead('4155550621');
        $this->realLead('4155550622');
        $tired = $this->realLead('4155550623');
        DB::table('lead_records')->where('id', $tired)->update(['dial_status' => 'NA', 'called_count' => 2]);

        $this->dialer()->tick();
        self::assertSame(['14155550622'], $this->dialedNumbers(), 'UP: the lead loaded last first; the one called twice is over the limit');
        DB::table('auto_dial_attempts')->update(['outcome' => 'no_answer', 'created_at' => now()->subMinutes(10)]);
        $this->dialer()->tick();
        self::assertSame(['14155550622', '14155550621'], $this->dialedNumbers());
    }

    public function test_the_lead_status_follows_every_call_as_on_a_vicidial_list(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        $this->vicidialRules(true);
        $this->campaignVicidial(['dial_statuses' => 'NEW -', 'local_call_time' => '24hours']);
        $first = $this->realLead('4155550631');
        $second = $this->realLead('4155550632');
        $third = $this->realLead('4155550633');
        $manual = $this->realLead('4155550634');
        DB::table('lead_records')->where('id', $manual)->update(['dial_status' => 'CALLBK']);
        $this->dialer()->tick();
        $this->assertDatabaseHas('lead_records', ['id' => $first, 'dial_status' => 'NEW', 'called_count' => 1]);
        self::assertNotNull(DB::table('lead_records')->where('id', $first)->value('last_called_at'));

        // Rung out: NA.
        DB::table('auto_dial_attempts')->where('lead_record_id', $first)->update(['created_at' => now()->subMinutes(5)]);
        $this->dialer()->tick();
        $this->assertDatabaseHas('lead_records', ['id' => $first, 'dial_status' => 'NA']);

        // Answered: INCALL while it waits for an agent, then the agent's disposition.
        $tracker = app(\App\Modules\CallControl\LiveCallTracker::class);
        $queue = 'org'.$this->org.'a'.$this->campaign;
        $tracker->handle(['Event' => 'QueueCallerJoin', 'Queue' => $queue, 'Linkedid' => '1765000040.1', 'Channel' => 'PJSIP/connectivo-00000040', 'CallerIDNum' => '14155550632']);
        $this->assertDatabaseHas('lead_records', ['id' => $second, 'dial_status' => 'INCALL']);
        $this->asMember($this->super);
        $call = ['client_ref' => (string) Str::uuid(), 'direction' => 'inbound', 'number' => '+14155550632', 'outcome' => 'completed', 'duration_seconds' => 40,
            'started_at' => now()->subMinute()->toIso8601String(), 'disposition' => 'not_interested', 'notes' => null, 'transferred_to' => null];
        $this->postJson('/api/v1/organizations/'.$this->org.'/softphone/calls', $call)->assertCreated();
        $this->assertDatabaseHas('lead_records', ['id' => $second, 'dial_status' => 'NOT_INTERESTED']);

        // Answered, but the customer leaves the queue before any agent: DROP.
        $tracker->handle(['Event' => 'QueueCallerJoin', 'Queue' => $queue, 'Linkedid' => '1765000040.2', 'Channel' => 'PJSIP/connectivo-00000041', 'CallerIDNum' => '14155550633']);
        $this->assertDatabaseHas('lead_records', ['id' => $third, 'dial_status' => 'INCALL']);
        $tracker->handle(['Event' => 'Hangup', 'Channel' => 'PJSIP/connectivo-00000041']);
        $this->assertDatabaseHas('lead_records', ['id' => $third, 'dial_status' => 'DROP']);

        // An agent's own call to a lead counts as a call and gives it its outcome (not answered: NA).
        $this->postJson('/api/v1/organizations/'.$this->org.'/softphone/calls', ['client_ref' => (string) Str::uuid(), 'direction' => 'outbound', 'number' => '4155550634',
            'outcome' => 'cancelled', 'duration_seconds' => 0, 'started_at' => now()->toIso8601String(), 'disposition' => null, 'notes' => null, 'transferred_to' => null])->assertCreated();
        $this->assertDatabaseHas('lead_records', ['id' => $manual, 'dial_status' => 'NA', 'called_count' => 1]);
    }

    public function test_with_vicidial_rules_the_lines_are_the_agents_times_the_auto_dial_level(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        $this->vicidialRules(true);
        $this->campaignVicidial(['dial_method' => 'RATIO', 'auto_dial_level' => '2', 'available_only_ratio_tally' => 'N']);
        foreach (range(10, 19) as $n) {
            $this->realLead('41555507'.$n);
        }
        $this->dialer()->tick();
        self::assertCount(2, $this->dialed, 'one agent at level 2: two lines');
        $this->getJson('/api/v1/organizations/'.$this->org.'/dialer-settings')->assertJsonPath('data.campaigns.0.dial_method', 'RATIO')->assertJsonPath('data.campaigns.0.auto_dial_level', '2');

        // MANUAL (or level 0) dials nothing by itself.
        DB::table('auto_dial_attempts')->update(['outcome' => 'no_answer', 'created_at' => now()->subMinutes(10)]);
        $this->campaignVicidial(['dial_method' => 'MANUAL']);
        $this->dialer()->tick();
        self::assertCount(2, $this->dialed);

        // The agent is on a call: Available Only Tally N still counts them, Y does not.
        $this->campaignVicidial(['dial_method' => 'RATIO', 'auto_dial_level' => '1.5']);
        DB::table('organization_memberships')->where('organization_id', $this->org)->where('user_id', $this->agent->id)
            ->update(['agent_call_state' => 'talking', 'agent_call_seen_at' => now()]);
        $this->campaignVicidial(['available_only_ratio_tally' => 'Y']);
        $this->dialer()->tick();
        self::assertCount(2, $this->dialed, 'Y: the only agent is on a call, so nobody is counted');
        $this->campaignVicidial(['available_only_ratio_tally' => 'N']);
        $this->dialer()->tick();
        self::assertCount(4, $this->dialed, 'N: the agent on a call counts; 1.5 lines round to two');
    }

    public function test_with_vicidial_rules_the_campaign_cid_or_the_area_codes_number_is_the_caller_id(): void
    {
        config(['dialer.auto_dial.any_number' => true, 'dialer.auto_dial.caller_id' => '4425293660']);
        $this->attest();
        $this->online('active');
        DB::table('campaign_dialer_settings')->updateOrInsert(['organization_id' => $this->org, 'campaign_id' => $this->campaign],
            ['dial_level' => 2, 'dial_timeout' => 37, 'time_zones' => '[]', 'states' => '[]', 'calls_per_round' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->realLead('4155550801');
        $this->realLead('2125550802');
        $this->realLead('4155550803');
        $this->dialer()->tick();
        self::assertSame('4425293660', $this->dialed[0]['caller_id'], 'without VICIdial rules: the dialer\'s own caller ID');

        $this->vicidialRules(true);
        DB::table('campaign_dialer_settings')->where('campaign_id', $this->campaign)->update(['calls_per_round' => 1]);
        $this->campaignVicidial(['campaign_cid' => '7185550100', 'use_custom_cid' => 'AREACODE'],
            ['ac_cid' => [['areacode' => '415', 'outbound_cid' => '4155559999', 'cid_description' => 'SF', 'active' => 'Y']]]);
        $this->dialer()->tick();
        self::assertSame('2125550802', substr((string) $this->dialed[1]['destination'], 1));
        self::assertSame('7185550100', $this->dialed[1]['caller_id'], 'no AC-CID number for 212: the Campaign CID');
        $this->dialer()->tick();
        self::assertSame('4155559999', $this->dialed[2]['caller_id'], 'AREACODE: the AC-CID number of 415');
    }

    public function test_adapt_hard_limit_climbs_while_agents_wait_and_drops_to_one_at_the_drop_limit(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        $this->vicidialRules(true);
        $this->campaignVicidial(['dial_method' => 'ADAPT_HARD_LIMIT', 'auto_dial_level' => '2', 'adaptive_maximum_level' => '3.0',
            'adaptive_dropped_percentage' => '3', 'adaptive_intensity' => '0', 'available_only_ratio_tally' => 'N']);
        foreach (range(10, 29) as $n) {
            $this->realLead('41555509'.$n);
        }
        $this->dialer()->tick();
        self::assertSame(2.1, \App\Modules\Dialing\AdaptiveDialLevel::current($this->org, $this->campaign)['level'], 'from its 2, one step up: an agent waits');
        self::assertCount(2, $this->dialed);
        $this->travel(5)->seconds();
        $this->dialer()->tick();
        self::assertSame(2.1, \App\Modules\Dialing\AdaptiveDialLevel::current($this->org, $this->campaign)['level'], 'adjusted at most every 15 seconds');

        // One customer in ten answered and left before an agent took them: 10% is over the 3% limit, so the level drops to 1.
        DB::table('auto_dial_attempts')->update(['outcome' => 'answered', 'created_at' => now()->subMinutes(5)]);
        DB::table('auto_dial_attempts')->insert(array_map(fn (int $i): array => ['organization_id' => $this->org, 'campaign_id' => $this->campaign, 'lead_record_id' => null,
            'number' => '1999555000'.$i, 'outcome' => 'answered', 'ring_seconds' => 37, 'created_at' => now()->subMinutes(5), 'dropped_at' => $i === 0 ? now()->subMinutes(4) : null], range(0, 7)));
        $this->travel(16)->seconds();
        $this->dialer()->tick();
        self::assertSame(1.0, \App\Modules\Dialing\AdaptiveDialLevel::current($this->org, $this->campaign)['level']);
        $this->asMember($this->super);
        $this->getJson('/api/v1/organizations/'.$this->org.'/dialer-settings')->assertOk()
            ->assertJsonPath('data.campaigns.0.adaptive_level', 1)->assertJsonPath('data.campaigns.0.drop_percent', 10);
    }

    public function test_a_customer_who_leaves_the_queue_before_an_agent_counts_as_a_drop(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        $lead = $this->realLead('4155551001');
        $this->dialer()->tick();
        $tracker = app(\App\Modules\CallControl\LiveCallTracker::class);
        $tracker->handle(['Event' => 'QueueCallerJoin', 'Queue' => 'org'.$this->org.'support', 'Linkedid' => '1765000050.1', 'Channel' => 'PJSIP/connectivo-00000050', 'CallerIDNum' => '14155551001']);
        $tracker->handle(['Event' => 'Hangup', 'Channel' => 'PJSIP/connectivo-00000050']);
        self::assertNotNull(DB::table('auto_dial_attempts')->where('lead_record_id', $lead)->value('dropped_at'));
        $this->assertDatabaseHas('lead_records', ['id' => $lead, 'dial_status' => 'DROP']);
        self::assertSame(100.0, \App\Modules\Dialing\AdaptiveDialLevel::dropPercent($this->org, [$this->campaign]));
    }

    public function test_drop_call_seconds_and_drop_action_go_with_each_call_and_the_safe_harbor_audio_is_written_for_the_call_server(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        foreach (range(10, 15) as $n) {
            $this->realLead('41555512'.$n);
        }
        $sounds = sys_get_temp_dir().'/dialer-sounds-'.Str::random(8);
        config(['dialer.asterisk.sounds_directory' => $sounds]);
        try {
            // A campaign that never set them: 30 seconds, then the call is hung up.
            $this->dialer()->tick();
            self::assertSame(30, $this->dialed[0]['drop_seconds']);
            self::assertSame('HANGUP', $this->dialed[0]['drop_action']);

            // AUDIO with the built-in message (also what VICIdial's old default "buzz" plays): written once as 8 kHz audio.
            DB::table('auto_dial_attempts')->update(['outcome' => 'answered', 'ended_at' => now()]);
            $this->campaignVicidial(['drop_call_seconds' => '12', 'drop_action' => 'AUDIO', 'safe_harbor_audio' => 'buzz']);
            $this->dialer()->tick();
            $last = end($this->dialed);
            self::assertSame(12, $last['drop_seconds']);
            self::assertSame('AUDIO', $last['drop_action']);
            self::assertStringStartsWith($sounds.'/safe-harbor-', $last['drop_audio']);
            self::assertFileExists($last['drop_audio'].'.sln');
            self::assertGreaterThan(100000, filesize($last['drop_audio'].'.sln'), 'about 13 seconds of 8 kHz 16-bit audio');

            // A clip of the Audio Library (16 kHz): played as it is, from its own file.
            $samples = pack('v*', ...array_map(fn (int $i): int => (int) (8000 * sin($i / 10)) & 0xFFFF, range(0, 15999)));
            $wave = 'RIFF'.pack('V', 36 + strlen($samples)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', strlen($samples)).$samples;
            $clip = DB::table('configuration_records')->insertGetId(['organization_id' => $this->org, 'kind' => 'audio-library', 'name' => 'Busy message', 'version' => 1,
                'fields' => json_encode(['purpose' => 'safe harbor']), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('local_audio_clips')->insert(['record_id' => $clip, 'pcm_wave' => base64_encode($wave)]);
            DB::table('auto_dial_attempts')->update(['outcome' => 'answered', 'ended_at' => now()]);
            $this->campaignVicidial(['safe_harbor_audio' => (string) $clip]);
            $this->dialer()->tick();
            $last = end($this->dialed);
            self::assertStringStartsWith($sounds.'/org'.$this->org.'-clip'.$clip.'-', $last['drop_audio']);
            self::assertSame($samples, file_get_contents($last['drop_audio'].'.sln16'));

            // IN_GROUP: the queue of the campaign chosen as Drop Transfer Group; the campaign itself or none hangs up.
            $this->asMember($this->super);
            $other = $this->postJson('/api/v1/organizations/'.$this->org.'/campaigns', ['code' => 'DRP'.Str::upper(Str::random(4)), 'name' => 'Overflow', 'kind' => 'outreach'])->assertCreated()->json('data');
            DB::table('auto_dial_attempts')->update(['outcome' => 'answered', 'ended_at' => now()]);
            $this->campaignVicidial(['drop_action' => 'IN_GROUP', 'drop_inbound_group' => $other['code']]);
            $this->dialer()->tick();
            $last = end($this->dialed);
            self::assertSame('IN_GROUP', $last['drop_action']);
            self::assertSame('org'.$this->org.'a'.$other['id'], $last['drop_queue']);
            DB::table('auto_dial_attempts')->update(['outcome' => 'answered', 'ended_at' => now()]);
            $this->campaignVicidial(['drop_inbound_group' => '---NONE---']);
            $this->dialer()->tick();
            self::assertSame('HANGUP', end($this->dialed)['drop_action']);

            // Without a sounds directory AUDIO cannot play: the call is hung up.
            config(['dialer.asterisk.sounds_directory' => '', 'dialer.softphone.queues_file' => '']);
            DB::table('auto_dial_attempts')->update(['outcome' => 'answered', 'ended_at' => now()]);
            $this->campaignVicidial(['drop_action' => 'AUDIO']);
            $this->dialer()->tick();
            self::assertSame('HANGUP', end($this->dialed)['drop_action']);
            self::assertArrayNotHasKey('drop_audio', end($this->dialed));
        } finally {
            array_map('unlink', glob($sounds.'/*') ?: []);
            @rmdir($sounds);
        }
    }

    public function test_the_campaigns_machine_settings_go_with_each_call_that_amd_listens_to(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        foreach (range(10, 19) as $n) {
            $this->realLead('41555514'.$n);
        }
        $sounds = sys_get_temp_dir().'/dialer-sounds-'.Str::random(8);
        config(['dialer.asterisk.sounds_directory' => $sounds]);
        $next = function (array $vicidial = []): array {
            DB::table('auto_dial_attempts')->update(['outcome' => 'answered', 'ended_at' => now()]);
            if ($vicidial !== []) {
                $this->campaignVicidial($vicidial);
            }
            $this->dialer()->tick();

            return end($this->dialed);
        };
        try {
            // AMD off: nothing about machines goes with the call.
            $this->settings(['amd_enabled' => false]);
            self::assertArrayNotHasKey('amd_action', $next());

            // AMD on, AMD send to Action N (VICIdial's default): a machine is hung up on, an unsure call goes to an agent.
            $this->settings(['amd_enabled' => true, 'amd_calls' => 'auto']);
            $call = $next();
            self::assertTrue($call['amd']);
            self::assertSame('HANGUP', $call['amd_action']);
            self::assertArrayNotHasKey('amd_unknown', $call);

            // Y with CPD AMD Action DISABLED: the Answering Machine Message (VICIdial's default vm-goodbye plays the built-in one), after WaitForSilence.
            $call = $next(['amd_send_to_vmx' => 'Y', 'cpd_amd_action' => 'DISABLED', 'am_message_exten' => 'vm-goodbye', 'waitforsilence_options' => '2000,2']);
            self::assertSame('MESSAGE', $call['amd_action']);
            self::assertStringStartsWith($sounds.'/am-message-', $call['amd_audio']);
            self::assertFileExists($call['amd_audio'].'.sln');
            self::assertSame('2000^2^30', $call['amd_wfs']);

            // INGROUP: another campaign's queue; the unknown action MESSAGE leaves the message on an unsure call too.
            $this->asMember($this->super);
            $other = $this->postJson('/api/v1/organizations/'.$this->org.'/campaigns', ['code' => 'AMG'.Str::upper(Str::random(4)), 'name' => 'Machines', 'kind' => 'outreach'])->assertCreated()->json('data');
            $call = $next(['cpd_amd_action' => 'INGROUP', 'amd_inbound_group' => $other['code'], 'cpd_unknown_action' => 'MESSAGE', 'waitforsilence_options' => '']);
            self::assertSame('INGROUP', $call['amd_action']);
            self::assertSame('org'.$this->org.'a'.$other['id'], $call['amd_queue']);
            self::assertSame('MESSAGE', $call['amd_unknown']);
            self::assertArrayNotHasKey('amd_wfs', $call);
            // DISPO and CALLMENU hang up.
            self::assertSame('HANGUP', $next(['cpd_amd_action' => 'CALLMENU', 'cpd_unknown_action' => 'DISABLED'])['amd_action']);

            // Voicemail Message Daily Limit 1: once a lead's machine got the message today, it is hung up on.
            $call = $next(['cpd_amd_action' => 'MESSAGE', 'vmm_daily_limit' => '1']);
            self::assertSame('MESSAGE', $call['amd_action']);
            $tracker = app(\App\Modules\CallControl\LiveCallTracker::class);
            $placed = DB::table('auto_dial_attempts')->orderByDesc('id')->first();
            DB::table('auto_dial_attempts')->where('id', $placed->id)->update(['outcome' => 'placed']);
            $tracker->handle(['Event' => 'UserEvent', 'UserEvent' => 'AmdMachine', 'Queue' => 'org'.$this->org.'a'.$this->campaign, 'Number' => $placed->number]);
            $tracker->handle(['Event' => 'UserEvent', 'UserEvent' => 'AmdMessage', 'Queue' => 'org'.$this->org.'a'.$this->campaign, 'Number' => $placed->number]);
            self::assertNotNull(DB::table('auto_dial_attempts')->where('id', $placed->id)->value('amd_message_at'));
            $method = new \ReflectionMethod(AutoDialer::class, 'forLead');
            $plan = ['amd_action' => 'MESSAGE', 'amd_unknown' => 'MESSAGE', 'amd_audio' => '/x/y', 'amd_daily_limit' => 1];
            self::assertSame('HANGUP', $method->invoke($this->dialer(), $plan, (int) $placed->lead_record_id, true)['amd_action']);
            self::assertSame('HANGUP', $method->invoke($this->dialer(), $plan, (int) $placed->lead_record_id, true)['amd_unknown']);
            self::assertSame('MESSAGE', $method->invoke($this->dialer(), ['amd_daily_limit' => 2] + $plan, (int) $placed->lead_record_id, true)['amd_action']);
        } finally {
            array_map('unlink', glob($sounds.'/*') ?: []);
            @rmdir($sounds);
        }
    }

    public function test_a_customer_nobody_took_within_drop_call_seconds_is_dropped_even_if_the_drop_group_takes_them(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        $lead = $this->realLead('4155551301');
        $this->dialer()->tick();
        $tracker = app(\App\Modules\CallControl\LiveCallTracker::class);
        $tracker->handle(['Event' => 'QueueCallerJoin', 'Queue' => 'org'.$this->org.'a'.$this->campaign, 'Linkedid' => '1765000060.1', 'Channel' => 'PJSIP/connectivo-00000060', 'CallerIDNum' => '14155551301']);
        // Another workspace's queue is ignored.
        $tracker->handle(['Event' => 'UserEvent', 'UserEvent' => 'AutoDrop', 'Queue' => 'org'.($this->org + 1000).'support', 'Number' => '14155551301', 'Action' => 'IN_GROUP']);
        self::assertNull(DB::table('auto_dial_attempts')->where('lead_record_id', $lead)->value('dropped_at'));
        $tracker->handle(['Event' => 'UserEvent', 'UserEvent' => 'AutoDrop', 'Queue' => 'org'.$this->org.'a'.$this->campaign, 'Number' => '14155551301', 'Action' => 'IN_GROUP', 'Status' => 'TIMEOUT']);
        self::assertNotNull(DB::table('auto_dial_attempts')->where('lead_record_id', $lead)->value('dropped_at'));
        $this->assertDatabaseHas('lead_records', ['id' => $lead, 'dial_status' => 'DROP']);
        self::assertSame(100.0, \App\Modules\Dialing\AdaptiveDialLevel::dropPercent($this->org, [$this->campaign]));
    }

    public function test_with_vicidial_rules_only_the_leads_the_filter_sql_lets_through_are_dialed(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        $this->vicidialRules(true);
        $this->asMember($this->super);
        $this->postJson('/api/v1/organizations/'.$this->org.'/filters', ['code' => 'AREA-415', 'name' => 'Area 415', 'sql' => "LEFT(phone_number,3) IN ('415')"])->assertCreated();
        $this->campaignVicidial(['dial_statuses' => 'NEW -', 'lead_filter_id' => 'AREA-415']);
        $this->realLead('2125551101');
        $this->realLead('4155551102');
        $this->realLead('3055551103');
        $this->dialer()->tick();
        self::assertSame(['14155551102'], $this->dialedNumbers(), 'only the 415 lead passes the Lead Filter');
    }

    public function test_a_customer_the_campaigns_bot_answers_is_an_answered_call_not_no_answer(): void
    {
        config(['dialer.bot_dialplan' => true, 'dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        $lead = $this->realLead('4155550901');
        $other = $this->realLead('4155550902');
        DB::table('voice_bots')->insert(['organization_id' => $this->org, 'name' => 'Voice bot', 'ip' => '203.0.113.10', 'did' => '77777', 'campaign_id' => $this->campaign,
            'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->campaignVicidial(['auto_dial_level' => '2']);
        $this->dialer()->tick();
        self::assertCount(2, $this->dialed);
        self::assertSame('77777', $this->dialed[0]['bot_did']);
        $tracker = app(\App\Modules\CallControl\LiveCallTracker::class);
        // A bot leg that did not answer, an agent's own call and another number change nothing.
        $tracker->handle(['Event' => 'DialEnd', 'Channel' => 'PJSIP/connectivo-00000060', 'DestChannel' => 'PJSIP/trk-203-0-113-10-00000061', 'CallerIDNum' => '14155550901', 'DialStatus' => 'NOANSWER']);
        $tracker->handle(['Event' => 'DialEnd', 'Channel' => 'PJSIP/1001-00000062', 'DestChannel' => 'PJSIP/trk-203-0-113-10-00000063', 'CallerIDNum' => '14155550901', 'DialStatus' => 'ANSWER']);
        $this->assertDatabaseHas('auto_dial_attempts', ['lead_record_id' => $lead, 'outcome' => 'placed']);
        // The customer picked up and the bot took the call: answered, the lead is on a call; the ring timer leaves it alone.
        $tracker->handle(['Event' => 'DialEnd', 'Channel' => 'PJSIP/connectivo-00000060', 'DestChannel' => 'PJSIP/trk-203-0-113-10-00000061', 'CallerIDNum' => '14155550901', 'DialStatus' => 'ANSWER']);
        $this->assertDatabaseHas('auto_dial_attempts', ['lead_record_id' => $lead, 'outcome' => 'answered']);
        $this->assertDatabaseHas('lead_records', ['id' => $lead, 'dial_status' => 'INCALL']);
        DB::table('auto_dial_attempts')->update(['created_at' => now()->subMinutes(2)]);
        $this->dialer()->tick();
        $this->assertDatabaseHas('auto_dial_attempts', ['lead_record_id' => $lead, 'outcome' => 'answered']);
        $this->assertDatabaseHas('lead_records', ['id' => $other, 'dial_status' => 'NA']);
        // A customer who picks up just after the ring timer closed the call still counts as answered.
        $late = $this->realLead('4155550903');
        DB::table('auto_dial_attempts')->insert(['organization_id' => $this->org, 'campaign_id' => $this->campaign, 'lead_record_id' => $late, 'number' => '14155550903',
            'outcome' => 'no_answer', 'ring_seconds' => 28, 'created_at' => now()->subSeconds(40)]);
        $tracker->handle(['Event' => 'DialEnd', 'Channel' => 'PJSIP/connectivo-00000064', 'DestChannel' => 'PJSIP/trk-203-0-113-10-00000065', 'CallerIDNum' => '14155550903', 'DialStatus' => 'ANSWER']);
        $this->assertDatabaseHas('auto_dial_attempts', ['lead_record_id' => $late, 'outcome' => 'answered']);
    }

    public function test_the_hopper_holds_the_minimum_hopper_level_and_the_dialer_takes_its_next_leads_from_it(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->campaignVicidial(['hopper_level' => '5', 'lead_order' => 'DOWN']);
        $leads = [];
        foreach (range(1, 8) as $i) {
            $leads[] = $this->realLead('41555507'.sprintf('%02d', $i));
        }
        $hopper = fn (): array => DB::table('dial_hopper')->where('campaign_id', $this->campaign)->orderBy('id')->pluck('lead_record_id')->map(fn ($id): int => (int) $id)->all();

        // Nobody signed in: the hopper is loaded all the same (as VICIdial's hopper script does) and nothing is dialed.
        $this->dialer()->tick();
        self::assertSame(array_slice($leads, 0, 5), $hopper(), 'the first five leads in List Order');
        self::assertSame([], $this->dialed);

        // An Active agent: the dialer takes the oldest lead in the hopper, and the hopper is topped up again.
        $this->online('active');
        $this->dialer()->tick();
        self::assertSame(['14155550701'], $this->dialedNumbers());
        self::assertSame(array_slice($leads, 1, 4), $hopper(), 'the dialed lead left the hopper');
        $this->dialer()->tick();
        self::assertSame(array_slice($leads, 1, 5), $hopper(), 'topped up to five while the first call rings');

        // A lead that no longer qualifies (an agent gave it SALE) leaves the hopper and is never dialed.
        DB::table('lead_records')->where('id', $leads[1])->update(['dial_status' => 'SALE']);
        DB::table('auto_dial_attempts')->update(['created_at' => now()->subMinutes(5)]);
        $this->dialer()->tick();
        self::assertSame(['14155550701', '14155550703'], $this->dialedNumbers());
        self::assertSame(array_slice($leads, 3, 3), $hopper());

        // A lower level: Auto Trim Hopper trims a hopper holding more than twice its level (the newest leads leave).
        $this->campaignVicidial(['hopper_level' => '1']);
        $this->dialer()->tick();
        self::assertSame(array_slice($leads, 3, 2), $hopper());

        // Every list of the campaign switched off: its hopper is emptied.
        DB::table('configuration_records')->where('kind', 'list-preferences')->where('name', (string) $this->list)
            ->update(['fields' => json_encode(['campaign_id' => $this->campaign, 'active' => false])]);
        $this->dialer()->tick();
        self::assertSame([], $hopper());
    }

    public function test_the_hopper_level_is_at_most_3000_and_the_automatic_level_follows_vicidial(): void
    {
        self::assertSame(3000, DialHopper::level(5000, [], 1, 1.0, 30));
        self::assertSame(1, DialHopper::level(0, [], 1, 1.0, 30));
        self::assertSame(50, DialHopper::level(50, ['use_auto_hopper' => 'N'], 10, 2.0, 30));
        // Automatic Hopper Level: ceil(multiplier x agents x Auto Dial Level x 60 / Dial Timeout), when that is more than the minimum.
        self::assertSame(40, DialHopper::level(1, ['use_auto_hopper' => 'Y', 'auto_hopper_multi' => '1.0'], 10, 2.0, 30));
        self::assertSame(50, DialHopper::level(50, ['use_auto_hopper' => 'Y', 'auto_hopper_multi' => '1.0'], 10, 2.0, 30));
        self::assertSame(3000, DialHopper::level(1, ['use_auto_hopper' => 'Y', 'auto_hopper_multi' => '4.0'], 500, 10.0, 10));

        // The campaign screen offers no level above 3000, and a campaign saved with more is refused.
        $field = collect(json_decode((string) file_get_contents(resource_path('campaign-vicidial.json')), true)['sections'])
            ->flatMap(fn (array $section): array => $section['fields'])->firstWhere('key', 'hopper_level');
        self::assertSame('3000', end($field['options']));
        $this->campaignVicidial(['hopper_level' => '3000']);
        self::assertSame(3000, app(CampaignSettings::class)->hopperLevel($this->org, $this->campaign));
        $base = '/api/v1/organizations/'.$this->org.'/campaigns';
        $row = collect($this->getJson($base.'?per_page=100')->json('data'))->firstWhere('id', $this->campaign);
        $options = $row['configuration']['options'];
        foreach ([['vicidial' => ['hopper_level' => '4000'] + $options['vicidial']], ['hopper_target' => 4000]] as $change) {
            $this->patchJson($base.'/'.$this->campaign, ['expected_revision' => $row['configuration']['revision'], 'options' => $change + $options])->assertStatus(422);
        }
    }

    public function test_each_bot_shows_how_many_of_its_calls_it_handed_to_an_agent_and_its_conversion(): void
    {
        config(['dialer.bot_dialplan' => true, 'dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        foreach (['4155550911', '4155550912', '4155550913', '4155550914'] as $phone) {
            $this->realLead($phone);
        }
        $bot = DB::table('voice_bots')->insertGetId(['organization_id' => $this->org, 'name' => 'Sales bot', 'ip' => '203.0.113.20', 'did' => '77778',
            'campaign_id' => $this->campaign, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->campaignVicidial(['auto_dial_level' => '4']);
        $this->dialer()->tick();
        self::assertCount(4, $this->dialed);
        self::assertSame(4, DB::table('auto_dial_attempts')->where('bot_id', $bot)->count(), 'each call records the bot it was sent to');

        $tracker = app(\App\Modules\CallControl\LiveCallTracker::class);
        $queue = 'org'.$this->org.'a'.$this->campaign;
        // The bot answers three customers (the fourth never picks up).
        foreach (['14155550911' => '70', '14155550912' => '71', '14155550913' => '72'] as $number => $n) {
            $tracker->handle(['Event' => 'DialEnd', 'Channel' => 'PJSIP/connectivo-000000'.$n, 'DestChannel' => 'PJSIP/trk-203-0-113-20-000001'.$n,
                'CallerIDNum' => $number, 'DialStatus' => 'ANSWER']);
        }
        // It hands two over to the agents: the bot calls the hand-over number itself with the customer's number as its caller ID, and
        // that call joins the campaign's queue (as the production bot does). An agent answers one of them; the other rings out.
        foreach (['14155550911' => '70', '14155550912' => '71'] as $number => $n) {
            $tracker->handle(['Event' => 'QueueCallerJoin', 'Queue' => $queue, 'Linkedid' => '17650000'.$n.'.9', 'Channel' => 'PJSIP/trk-203-0-113-20-000002'.$n, 'CallerIDNum' => $number]);
        }
        $tracker->handle(['Event' => 'DialEnd', 'Channel' => 'PJSIP/trk-203-0-113-20-00000271', 'DestChannel' => 'PJSIP/1001-00000081', 'CallerIDNum' => '14155550912', 'DialStatus' => 'NOANSWER']);
        $tracker->handle(['Event' => 'DialEnd', 'Channel' => 'PJSIP/trk-203-0-113-20-00000270', 'DestChannel' => 'PJSIP/1001-00000080', 'CallerIDNum' => '14155550911', 'DialStatus' => 'ANSWER']);

        $this->asMember($this->super);
        $url = '/api/v1/organizations/'.$this->org.'/bots';
        $results = collect($this->getJson($url)->assertOk()->assertJsonPath('data.period', 'today')->json('data.bots'))->firstWhere('id', $bot)['results'];
        self::assertSame(['dialed' => 4, 'answered' => 3, 'transferred' => 2, 'connected' => 1, 'transfer_rate' => 66.7, 'connect_rate' => 50, 'conversion' => 33.3], $results);
        // Older calls count in the longer periods only.
        DB::table('auto_dial_attempts')->where('bot_id', $bot)->update(['created_at' => now()->subDays(3)]);
        $today = collect($this->getJson($url)->json('data.bots'))->firstWhere('id', $bot)['results'];
        self::assertSame(['dialed' => 0, 'answered' => 0, 'transferred' => 0, 'connected' => 0, 'transfer_rate' => null, 'connect_rate' => null, 'conversion' => null], $today);
        self::assertSame(33.3, collect($this->getJson($url.'?period=7d')->assertOk()->json('data.bots'))->firstWhere('id', $bot)['results']['conversion']);
        $this->getJson($url.'?period=year')->assertStatus(422);
    }

    public function test_a_lists_own_local_call_time_and_campaign_cid_override_are_used_for_its_leads(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-14 12:00:00 UTC');
        try {
            config(['dialer.auto_dial.any_number' => true, 'dialer.auto_dial.caller_id' => '4425293660']);
            $this->attest();
            $this->online('active');
            $this->campaignVicidial(['campaign_cid' => '2125550000']);
            // A call time that is closed at noon.
            DB::table('call_times')->insert(['organization_id' => $this->org, 'kind' => 'call', 'code' => 'NIGHT', 'name' => 'Night', 'default_start' => 2000, 'default_stop' => 2300,
                'days' => '{}', 'state_rules' => '[]', 'holiday_rules' => '[]', 'revision' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $this->realLead('4155550701');
            $vicidial = fn (array $fields) => DB::table('configuration_records')->updateOrInsert(['organization_id' => $this->org, 'kind' => 'list-vicidial', 'name' => (string) $this->list],
                ['fields' => json_encode($fields), 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);

            // The list's Local Call Time wins over the campaign's (24 hours): closed now, nothing is dialed.
            $vicidial(['local_call_time' => 'NIGHT']);
            $this->dialer()->tick();
            self::assertSame([], $this->dialed);

            // "campaign" uses the campaign's call time again; the list's Campaign CID Override is the caller ID.
            $vicidial(['local_call_time' => 'campaign', 'campaign_cid_override' => '(305) 555-0199']);
            $this->dialer()->tick();
            self::assertSame(['14155550701'], $this->dialedNumbers());
            self::assertSame('3055550199', $this->dialed[0]['caller_id']);

            // On the Modify list screen the Local Call Time is "campaign" or a call time of this workspace.
            $this->asMember($this->super);
            $url = '/api/v1/organizations/'.$this->org.'/lead-lists/'.$this->list.'/vicidial';
            $version = $this->getJson($url)->assertOk()->json('data.version');
            $this->putJson($url, ['expected_version' => $version, 'settings' => ['local_call_time' => 'NOT-A-TIME']])->assertUnprocessable();
            $this->putJson($url, ['expected_version' => $version, 'settings' => ['local_call_time' => 'NIGHT']])->assertOk()->assertJsonPath('data.settings.local_call_time', 'NIGHT');
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    public function test_a_campaign_set_to_active_n_dials_nothing_and_its_hopper_empties(): void
    {
        config(['dialer.auto_dial.any_number' => true]);
        $this->attest();
        $this->online('active');
        $this->realLead('4155550801');
        $this->realLead('4155550802');
        $hopper = fn (): int => DB::table('dial_hopper')->where('campaign_id', $this->campaign)->count();

        $this->campaignVicidial(['active' => 'N']);
        $this->dialer()->tick();
        self::assertSame([], $this->dialed, 'Active N: nothing is dialed');
        self::assertSame(0, $hopper(), 'and no lead waits in its hopper');
        $this->asMember($this->super);
        $row = collect($this->getJson('/api/v1/organizations/'.$this->org.'/dialer-settings/hopper')->assertOk()->json('data.queue'))->firstWhere('campaign_id', $this->campaign);
        self::assertSame(0, $row['lines']);
        self::assertStringContainsString('not active', $row['blockers'][0]);

        $this->campaignVicidial(['active' => 'Y']);
        $this->dialer()->tick();
        self::assertCount(1, $this->dialed, 'Active Y: it dials again');

        // The dialer's own option (set from the campaign list or the assistant) counts too: Paused stops it.
        DB::table('auto_dial_attempts')->update(['created_at' => now()->subMinutes(5)]);
        $this->asMember($this->super);
        $base = '/api/v1/organizations/'.$this->org.'/campaigns';
        $row = collect($this->getJson($base.'?per_page=100')->json('data'))->firstWhere('id', $this->campaign);
        $this->patchJson($base.'/'.$this->campaign, ['expected_revision' => $row['configuration']['revision'],
            'options' => ['requested_status' => 'Paused'] + $row['configuration']['options']])->assertOk();
        $this->dialer()->tick();
        self::assertCount(1, $this->dialed, 'Paused: nothing more is dialed');
    }
}
