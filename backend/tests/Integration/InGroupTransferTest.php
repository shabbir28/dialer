<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\CallControl\LiveCallTracker;
use App\Modules\Identity\User;
use App\Modules\Provider\CallProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** VICIdial In-Groups on the call server: their queues, and an agent's LOCAL CLOSER transfer into one where the customer waits. */
final class InGroupTransferTest extends WorkspaceTestCase
{
    private int $org;
    private User $super;
    private User $agent;
    private User $closer;
    private string $queues;
    private \ArrayObject $sent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->queues = tempnam(sys_get_temp_dir(), 'q');
        config(['dialer.softphone.queues_file' => $this->queues, 'dialer.softphone.did_routes_file' => tempnam(sys_get_temp_dir(), 'r'),
            'dialer.softphone.endpoints_file' => tempnam(sys_get_temp_dir(), 'e'), 'dialer.softphone.secret' => 'synthetic-secret']);
        [$super, $organization] = $this->member();
        $this->super = $super;
        $this->org = $organization->id;
        $this->asMember($super);
        $this->sent = new \ArrayObject();
        $this->app->bind(CallProvider::class, fn () => new class($this->sent) implements CallProvider {
            public function __construct(private \ArrayObject $sent) {}

            public function supports(string $operation): bool
            {
                return true;
            }

            public function perform(int $organizationId, string $operation, array $parameters): array
            {
                $this->sent->append([$operation, $parameters]);

                return ['mode' => 'live', 'dispatched' => true, 'provider_ref' => 'test'];
            }
        });
        $this->agent = $this->person('Junior', '1001');
        $this->closer = $this->person('Senior', '1002');
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $this->closer->id, 'payload' => '', 'last_activity' => now()->timestamp]);
    }

    private function person(string $name, string $extension): User
    {
        $id = $this->postJson('/api/v1/identity/users', ['name' => $name, 'email' => Str::lower($name).'.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678',
            'role' => 'agent', 'organization_id' => $this->org])->assertCreated()->json('data.id');
        DB::table('carrier_assets')->insert(['organization_id' => $this->org, 'code' => 'EP'.$extension, 'kind' => 'endpoint', 'name' => 'Phone '.$extension]);
        DB::table('configuration_records')->insert(['organization_id' => $this->org, 'kind' => 'extension-profiles', 'name' => 'Phone '.$extension, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            'fields' => json_encode(['assigned_user_id' => $id, 'softphone' => 'Yes', 'status' => 'Active', 'number' => $extension, 'asset_code' => 'EP'.$extension])]);

        return User::find($id);
    }

    /** @return array<string, list<string>> queue name => its lines (strategy, music, members) */
    private function queueFile(): array
    {
        $sections = [];
        $current = null;
        foreach (preg_split('/\R/', (string) file_get_contents($this->queues)) as $line) {
            if (preg_match('/^\[(.+)\]$/', $line, $m) === 1) {
                $current = $m[1];
                $sections[$current] = [];
            } elseif ($current !== null && (str_starts_with($line, 'member => ') || str_starts_with($line, 'strategy=') || str_starts_with($line, 'musicclass='))) {
                $sections[$current][] = $line;
            }
        }

        return $sections;
    }

    public function test_an_agent_sends_a_customer_to_an_allowed_in_group_where_only_its_agents_take_the_call(): void
    {
        $base = '/api/v1/organizations/'.$this->org;
        // Two in-groups: seniors (the closer, rank 5), and the one a call nobody takes goes to.
        $overflow = $this->postJson($base.'/inbound-groups', ['code' => 'OVERFLOW', 'name' => 'Overflow', 'active' => 'Y'])->assertCreated();
        $this->postJson($base.'/inbound-groups', ['code' => 'SENIOR', 'name' => 'Senior closers', 'active' => 'Y',
            'settings' => ['next_agent_call' => 'inbound_group_rank', 'drop_call_seconds' => '120', 'drop_action' => 'IN_GROUP', 'drop_inbound_group' => 'OVERFLOW', 'moh_context' => 'default'],
            'agents' => [['user_id' => $this->closer->id, 'rank' => 5, 'grade' => 1]]])->assertCreated();
        $this->postJson($base.'/inbound-groups', ['code' => 'OFF', 'name' => 'Switched off', 'active' => 'N', 'agents' => [['user_id' => $this->closer->id, 'rank' => 0, 'grade' => 1]]])->assertCreated();
        $senior = (int) DB::table('inbound_groups')->where('organization_id', $this->org)->where('code', 'SENIOR')->value('id');
        $other = (int) DB::table('inbound_groups')->where('organization_id', $this->org)->where('code', 'OVERFLOW')->value('id');
        $queue = 'org'.$this->org.'i'.$senior;

        // Saving the in-groups wrote their queues: the in-group's agents only, by rank; an inactive in-group has none.
        $file = $this->queueFile();
        self::assertSame(['strategy=random', 'musicclass=default', 'member => PJSIP/1002,4'], $file[$queue]);
        self::assertSame(['strategy=random', 'musicclass=default'], $file['org'.$this->org.'i'.$other]);
        self::assertArrayNotHasKey('org'.$this->org.'i'.DB::table('inbound_groups')->where('code', 'OFF')->where('organization_id', $this->org)->value('id'), $file);

        // The junior's campaign allows the SENIOR in-group (and names one that does not exist).
        $campaign = $this->postJson($base.'/campaigns', ['code' => 'JR'.Str::upper(Str::random(4)), 'name' => 'Juniors', 'kind' => 'outreach',
            'options' => ['vicidial' => ['xfer_groups' => 'SENIOR NOPE', 'default_xfer_group' => 'SENIOR']]])->assertCreated()->json('data.id');
        $this->putJson($base.'/campaign-assignments/'.$this->agent->id, ['campaign_ids' => [$campaign]])->assertOk();

        $this->asMember($this->agent);
        $this->getJson($base.'/softphone/transfer-targets')->assertOk()
            ->assertJsonPath('data.queues.0', ['id' => $queue, 'name' => 'SENIOR - Senior closers']);
        $tracker = app(LiveCallTracker::class);
        $tracker->handle(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b', 'Linkedid' => '1796754745.12']);
        $tracker->handle(['Event' => 'DialEnd', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b', 'DialStatus' => 'ANSWER', 'Linkedid' => '1796754745.12']);
        // Only an in-group the campaign allows.
        $this->postJson($base.'/softphone/queue-transfer', ['queue' => 'org'.$this->org.'i'.$other])->assertUnprocessable();
        $this->postJson($base.'/softphone/queue-transfer', ['queue' => 'org'.$this->org.'i1; Hangup'])->assertUnprocessable();
        $this->postJson($base.'/softphone/queue-transfer', ['queue' => $queue])->assertOk()->assertJsonPath('data.dispatched', true);
        self::assertSame(['queue-transfer', ['queue' => $queue, 'drop_seconds' => 120, 'drop_action' => 'IN_GROUP', 'drop_queue' => 'org'.$this->org.'i'.$other,
            'channel' => 'PJSIP/connectivo-0000000b']], $this->sent[0]);

        // The junior left (the customer's channel was moved); the customer now waits in the in-group: its agent sees the call on the
        // Queue list, the junior, who is not in it, does not.
        $tracker->handle(['Event' => 'Hangup', 'Channel' => 'PJSIP/1001-0000000a', 'Linkedid' => '1796754745.12']);
        $tracker->handle(['Event' => 'QueueCallerJoin', 'Queue' => $queue, 'Linkedid' => '1796754745.12', 'Channel' => 'PJSIP/connectivo-0000000b', 'CallerIDNum' => '14155550101']);
        $this->getJson($base.'/softphone/queue')->assertOk()->assertJsonPath('data.total', 0);
        $this->asMember($this->closer);
        $this->getJson($base.'/softphone/queue')->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.calls.0.queue', $queue);
    }

    public function test_a_3_way_with_an_in_group_keeps_the_agent_with_the_customer_until_its_agent_answers(): void
    {
        $base = '/api/v1/organizations/'.$this->org;
        $hungUp = new \ArrayObject();
        $this->app->instance(\App\Modules\CallControl\ConferenceHangup::class, new class($hungUp) extends \App\Modules\CallControl\ConferenceHangup {
            public function __construct(private \ArrayObject $hungUp) {}

            public function channels(array $channels): void
            {
                foreach ($channels as $channel) {
                    $this->hungUp->append($channel);
                }
            }
        });
        $this->postJson($base.'/inbound-groups', ['code' => 'SENIOR', 'name' => 'Senior closers', 'active' => 'Y', 'settings' => ['drop_call_seconds' => '90'],
            'agents' => [['user_id' => $this->closer->id, 'rank' => 0, 'grade' => 1]]])->assertCreated();
        $this->postJson($base.'/inbound-groups', ['code' => 'OTHER', 'name' => 'Not allowed', 'active' => 'Y'])->assertCreated();
        $queue = 'org'.$this->org.'i'.DB::table('inbound_groups')->where('organization_id', $this->org)->where('code', 'SENIOR')->value('id');
        $other = 'org'.$this->org.'i'.DB::table('inbound_groups')->where('organization_id', $this->org)->where('code', 'OTHER')->value('id');
        $campaign = $this->postJson($base.'/campaigns', ['code' => 'JR'.Str::upper(Str::random(4)), 'name' => 'Juniors', 'kind' => 'outreach',
            'options' => ['vicidial' => ['xfer_groups' => 'SENIOR']]])->assertCreated()->json('data.id');
        $this->putJson($base.'/campaign-assignments/'.$this->agent->id, ['campaign_ids' => [$campaign]])->assertOk();
        $this->asMember($this->agent);
        $tracker = app(LiveCallTracker::class);
        $tracker->handle(['Event' => 'DialBegin', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b', 'Linkedid' => '1796754745.12', 'DestCallerIDNum' => '14155550101']);
        $tracker->handle(['Event' => 'DialEnd', 'Channel' => 'PJSIP/1001-0000000a', 'DestChannel' => 'PJSIP/connectivo-0000000b', 'DialStatus' => 'ANSWER', 'Linkedid' => '1796754745.12']);

        $this->postJson($base.'/softphone/warm-transfer', ['queue' => $other])->assertUnprocessable();
        $this->postJson($base.'/softphone/warm-transfer', ['queue' => $queue, 'extension' => '1002'])->assertUnprocessable();
        $this->postJson($base.'/softphone/warm-transfer', ['queue' => $queue])->assertOk()->assertJsonPath('data.state', 'consulting')
            ->assertJsonPath('data.connect', 'QUEUE')->assertJsonPath('data.extension', 'SENIOR');
        [$operation, $input] = $this->sent[0];
        self::assertSame('warm-start', $operation);
        self::assertSame([$queue, 90, 'PJSIP/1001-0000000a', 'PJSIP/connectivo-0000000b'], [$input['queue'], $input['wait_seconds'], $input['agent_channel'], $input['channel']]);
        $room = $input['room'];
        $this->postJson($base.'/softphone/warm-transfer', ['queue' => $queue])->assertStatus(409);

        // Nobody of the in-group answered yet: the 3-way cannot be left, and cancelling ends only this consult's Local channel.
        $this->getJson($base.'/softphone/warm-transfer')->assertOk()->assertJsonPath('data.consult_joined', false);
        $this->postJson($base.'/softphone/warm-transfer/merge')->assertStatus(409);
        $this->postJson($base.'/softphone/warm-transfer/cancel')->assertOk()->assertJsonPath('data.state', 'none');
        self::assertSame(['warm-cancel', 'Local/'.$queue.'-'.$room.'@dialer-ingroup-consult-'], [$this->sent[1][0], $this->sent[1][1]['consult_prefix']]);

        // Again; this time the in-group's agent answers: the Local channel joins the room, the agent leaves the 3-way.
        $this->postJson($base.'/softphone/warm-transfer', ['queue' => $queue])->assertOk();
        $room = $this->sent[2][1]['room'];
        $local = 'Local/'.$queue.'-'.$room.'@dialer-ingroup-consult-0000001f;1';
        foreach (['PJSIP/1001-0000000a', 'PJSIP/connectivo-0000000b', $local] as $channel) {
            $tracker->handle(['Event' => 'ConfbridgeJoin', 'Conference' => $room, 'Channel' => $channel]);
        }
        $this->getJson($base.'/softphone/warm-transfer')->assertOk()->assertJsonPath('data.consult_joined', true);
        $this->postJson($base.'/softphone/warm-transfer/merge')->assertOk()->assertJsonPath('data.state', 'conference');
        $tracker->handle(['Event' => 'ConfbridgeLeave', 'Conference' => $room, 'Channel' => 'PJSIP/1001-0000000a']);
        $tracker->handle(['Event' => 'Hangup', 'Channel' => 'PJSIP/1001-0000000a']);
        self::assertCount(0, $hungUp, 'the customer and the in-group agent stay together');

        // The in-group's agent hangs up: the customer, now alone in the room, is hung up too.
        $tracker->handle(['Event' => 'ConfbridgeLeave', 'Conference' => $room, 'Channel' => $local]);
        $tracker->handle(['Event' => 'Hangup', 'Channel' => $local]);
        self::assertSame(['PJSIP/connectivo-0000000b'], $hungUp->getArrayCopy());
    }

    public function test_an_agent_whose_campaign_allows_no_in_group_is_offered_none(): void
    {
        $base = '/api/v1/organizations/'.$this->org;
        $this->postJson($base.'/inbound-groups', ['code' => 'SENIOR', 'name' => 'Senior closers', 'active' => 'Y'])->assertCreated();
        $campaign = $this->postJson($base.'/campaigns', ['code' => 'JR'.Str::upper(Str::random(4)), 'name' => 'Juniors', 'kind' => 'outreach', 'options' => ['vicidial' => ['allow_closers' => 'Y']]])
            ->assertCreated()->json('data.id');
        $this->putJson($base.'/campaign-assignments/'.$this->agent->id, ['campaign_ids' => [$campaign]])->assertOk();
        $this->asMember($this->agent);
        $queues = $this->getJson($base.'/softphone/transfer-targets')->assertOk()->json('data.queues');
        self::assertSame([], array_values(array_filter($queues, fn (array $q): bool => str_contains($q['id'], 'i'))));
        $id = DB::table('inbound_groups')->where('organization_id', $this->org)->value('id');
        $this->postJson($base.'/softphone/queue-transfer', ['queue' => 'org'.$this->org.'i'.$id])->assertUnprocessable();
    }
}
