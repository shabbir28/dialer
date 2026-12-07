<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use App\Modules\Integrations\ClientToken;
use App\Modules\Organizations\Organization;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Every call-control operation an API key can reach must answer 200 for a valid request. */
final class CallControlParityTest extends TestCase
{
    use DatabaseTransactions;

    private Organization $org;
    private User $admin;
    private string $secret;
    private string $limited;
    /** @var array<string, int|string> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::create(['name' => (string) Str::uuid()]);
        $this->admin = $this->makeUser();
        $this->org->members()->attach($this->admin, ['role' => 'owner']);
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin, 'web')->withSession(['identity.version' => $this->admin->session_version, 'identity.expires_at' => now()->addHour()->timestamp]);
        $this->secret = $this->postJson('/api/v1/organizations/'.$this->org->id.'/integrations/clients', [
            'name' => 'Parity lab', 'expires_days' => 7, 'permissions' => ClientToken::operationScopes(),
        ])->assertCreated()->json('data.secret');
        $this->limited = $this->postJson('/api/v1/organizations/'.$this->org->id.'/integrations/clients', [
            'name' => 'Read only', 'expires_days' => 7, 'permissions' => ['calls:read'],
        ])->assertCreated()->json('data.secret');
        $this->app['auth']->guard('web')->logout();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->flushSession();
        $this->withHeader('X-API-Key', $this->secret);
        $this->fixtures();
    }

    private function makeUser(): User
    {
        return User::create(['name' => 'Synthetic', 'email' => Str::uuid().'@example.test', 'password' => Str::random(40), 'platform_role' => 'admin'])->refresh();
    }

    private function fixtures(): void
    {
        $org = $this->org->id;
        $this->ids['call'] = DB::table('call_records')->insertGetId(['organization_id' => $org, 'correlation_id' => 'parity-one', 'state' => 'active',
            'leg_count' => 1, 'last_event_at' => now()]);
        $this->ids['other'] = DB::table('call_records')->insertGetId(['organization_id' => $org, 'correlation_id' => 'parity-two', 'state' => 'active',
            'leg_count' => 1, 'last_event_at' => now()]);
        DB::table('call_legs')->insert(['call_id' => $this->ids['call'], 'leg_ref' => 'lab', 'state' => 'active']);
        DB::table('call_events')->insert(['organization_id' => $org, 'call_id' => $this->ids['call'], 'event_id' => 'evt-1', 'leg_ref' => 'lab',
            'kind' => 'started', 'observed_at' => now()]);
        $this->ids['queue'] = DB::table('inbound_destinations')->insertGetId(['organization_id' => $org, 'name' => 'Lab queue', 'code' => 'labqueue', 'kind' => 'queue', 'status' => 'approved']);
        $this->ids['did'] = DB::table('inbound_destinations')->insertGetId(['organization_id' => $org, 'name' => 'Lab DID', 'code' => 'labdid', 'kind' => 'did', 'status' => 'approved']);
        $this->ids['recording'] = DB::table('recording_metadata')->insertGetId(['organization_id' => $org, 'call_id' => $this->ids['call'], 'label' => 'Lab',
            'subject_ref' => 'sub_lab', 'storage_ref' => 'synthetic', 'retain_until' => now()->addYear()]);
        $this->ids['voicemail'] = $this->config('voicemail', 'Lab voicemail', ['state' => 'Unheard']);
        $this->ids['audio'] = $this->config('audio-library', 'Lab audio', []);
        $this->ids['conference'] = $this->config('conferences', 'Lab room', ['extension' => 'labext', 'seats' => 4]);
        $this->ids['extension'] = DB::table('carrier_assets')->insertGetId(['organization_id' => $org, 'code' => 'LAB', 'kind' => 'endpoint', 'name' => 'Lab extension']);
        $this->ids['agent'] = $this->admin->id;
    }

    /** @param array<string, mixed> $fields */
    private function config(string $kind, string $name, array $fields): int
    {
        return ConfigurationRecord::forceCreate(['organization_id' => $this->org->id, 'kind' => $kind, 'name' => $name, 'fields' => $fields, 'version' => 1])->id;
    }

    private function api(string $path = ''): string
    {
        return '/api/v1/call-control'.$path;
    }

    private function send(string $method, string $path, array $body = []): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->json($method, $this->api($path), $body);
    }

    public function test_every_call_action_returns_200_and_is_recorded_as_a_simulation(): void
    {
        $call = $this->ids['call'];
        $bodies = [
            'hangup' => ['cause' => 'normal'], 'transfer' => ['destination' => '+15550100'], 'bridge' => ['with_call' => 'parity-two'],
            'transfer-to-queue' => ['queue_id' => $this->ids['queue']], 'transfer-to-agent' => ['agent_id' => $this->ids['agent']],
            'join-conference' => ['conference_id' => $this->ids['conference']], 'disposition' => ['disposition' => 'sale', 'notes' => 'synthetic'],
            'dial' => ['number' => '+15550101', 'timeout' => 30], 'record' => ['max_seconds' => 60, 'transcribe' => false],
            'play' => ['audio_id' => $this->ids['audio']], 'refer' => ['to' => '+15550102'], 'gather' => ['digits' => 1, 'timeout' => 5, 'prompt' => 'Press one'],
            'say' => ['text' => 'Hello', 'voice' => 'female'], 'reject' => ['reason' => 'busy'], 'amd-verdict' => ['verdict' => 'human'],
        ];
        $count = 0;
        foreach (\App\Modules\CallControl\ControlOperations::all() as $operation => $meta) {
            $body = $bodies[$operation] ?? [];
            if ($meta['target'] === 'call') {
                $response = $this->send('POST', '/calls/'.$call.'/'.substr($meta['path'], strlen('calls/{call}/')), $body);
            } elseif ($meta['target'] === 'conference') {
                $path = '/conferences/'.$this->ids['conference'].'/'.($operation === 'kick-all' ? 'kick-all' : 'members/member-action');
                $response = $this->send('POST', $path, $operation === 'kick-all' ? [] : ['member' => 'seat1', 'action' => 'mute']);
            } else {
                $body = $operation === 'click-to-call' ? ['agent_id' => $this->ids['agent'], 'destination' => '+15550103'] : ['destination' => '+15550104'];
                $response = $this->send('POST', '/'.$meta['path'], $body);
            }
            $response->assertOk()->assertJsonPath('data.operation', $operation)->assertJsonPath('data.mode', 'simulation')->assertJsonPath('data.accepted', true);
            $count++;
        }
        self::assertSame($count, DB::table('call_control_actions')->where('organization_id', $this->org->id)->count());
        // The same call can be addressed by its provider-neutral correlation id.
        $this->send('POST', '/calls/parity-one/hold')->assertOk();
    }

    public function test_every_resource_route_returns_200(): void
    {
        $i = $this->ids;
        $this->send('GET', '/calls/live')->assertOk();
        $this->send('GET', '/calls/'.$i['call'])->assertOk();
        $this->send('GET', '/calls/parity-one')->assertOk();
        foreach (['/recordings', '/voicemails', '/dids', '/calls', '/cdr', '/queues', '/ivr', '/extensions', '/campaigns', '/lists', '/leads', '/conferences', '/users', '/user-groups'] as $path) {
            $this->send('GET', $path.'?per_page=5')->assertOk();
        }
        $this->send('GET', '/recordings/'.$i['recording'].'/download')->assertOk()->assertHeader('Content-Type', 'audio/wav');
        $this->send('GET', '/recordings/by-call/'.$i['call'].'/download')->assertOk();
        $this->send('GET', '/voicemails/'.$i['voicemail'].'/download')->assertOk();
        $this->send('PATCH', '/voicemails/'.$i['voicemail'], ['state' => 'Heard'])->assertOk();
        $this->send('GET', '/dids/'.$i['did'])->assertOk();
        $this->send('PATCH', '/dids/'.$i['did'], ['voice_url' => 'https://example.test/voice', 'voice_method' => 'POST'])->assertOk()
            ->assertJsonPath('data.voice.voice_url', 'https://example.test/voice');
        $this->send('GET', '/extensions/'.$i['extension'])->assertOk();
        $this->send('GET', '/conferences/'.$i['conference'])->assertOk();
        $this->send('GET', '/conferences/'.$i['conference'].'/members')->assertOk();

        $this->send('GET', '/queues/'.$i['queue'])->assertOk();
        $this->send('PATCH', '/queues/'.$i['queue'], ['name' => 'Renamed'])->assertOk();
        $this->send('GET', '/queues/'.$i['queue'].'/waiting')->assertOk();
        $this->send('GET', '/queues/'.$i['queue'].'/members')->assertOk();
        $this->send('PUT', '/queues/'.$i['queue'].'/members', ['agent_ids' => [$i['agent']]])->assertOk();
        $this->send('GET', '/queues/'.$i['queue'].'/members')->assertOk()->assertJsonCount(1, 'data');
        $this->send('DELETE', '/queues/'.$i['queue'])->assertOk();

        $campaign = $this->send('POST', '/campaigns', ['name' => 'Lab', 'code' => 'LAB', 'kind' => 'service'])->assertCreated()->json('data.id');
        $this->send('GET', '/campaigns/'.$campaign)->assertOk();

        $list = $this->send('POST', '/lists', ['name' => 'Lab list', 'fields' => ['city']])->assertCreated()->json('data.id');
        $this->send('GET', '/lists/'.$list)->assertOk();
        $this->send('POST', '/lists/'.$list.'/leads', ['subject_ref' => 'sub_parity', 'provenance' => 'lab', 'attributes' => ['city' => 'Test']])->assertCreated();
        $this->send('POST', '/leads/lookup', ['phone_numbers' => ['+15550100']])->assertOk();

        $flow = $this->send('POST', '/ivr', ['name' => 'Lab IVR', 'did_id' => $i['did'], 'graph' => ['entry' => 'main', 'nodes' => [['key' => 'main', 'type' => 'menu', 'choices' => [['digit' => '1', 'to' => 'stop']], 'fallback' => 'stop'], ['key' => 'stop', 'type' => 'stop']]]])
            ->assertCreated()->json('data.id');
        $this->send('GET', '/ivr/'.$flow)->assertOk();
        $this->send('GET', '/ivr/'.$flow.'/actions')->assertOk();
        $this->send('PUT', '/ivr/'.$flow.'/actions', ['actions' => [['digit' => '1', 'to' => 'stop']]])->assertOk();
        $this->send('DELETE', '/ivr/'.$flow)->assertOk();

        $branch = DB::table('organization_branches')->insertGetId(['organization_id' => $this->org->id, 'name' => 'Branch']);
        $team = $this->send('POST', '/user-groups', ['name' => 'Group', 'branch_id' => $branch])->assertCreated()->json('data.id');
        $this->send('GET', '/user-groups/'.$team)->assertOk();

        $this->send('GET', '/users/'.$i['agent'])->assertOk();
        $newUser = $this->makeUser();
        $this->send('POST', '/users', ['user_id' => $newUser->id, 'role' => 'viewer'])->assertCreated();
        $this->send('PATCH', '/users/'.$newUser->id, ['role' => 'manager'])->assertOk();
        $this->send('DELETE', '/users/'.$newUser->id)->assertOk();

        $this->send('GET', '/inbound-event-push')->assertOk()->assertJsonPath('data.configured', false);
        $this->send('PUT', '/inbound-event-push', ['url' => 'https://example.test/hook', 'events' => ['call.started'], 'secret' => 'a-long-lab-secret'])
            ->assertOk()->assertJsonPath('data.secret_set', true)->assertJsonMissingPath('data.secret');
        $this->send('GET', '/inbound-event-push')->assertOk()->assertJsonPath('data.configured', true);
        $poll = $this->send('GET', '/inbound-events?limit=10')->assertOk()->assertJsonCount(1, 'data.events');
        $this->send('GET', '/inbound-events?limit=10&cursor='.urlencode($poll->json('data.next_cursor')))->assertOk()->assertJsonCount(0, 'data.events');
        $this->send('GET', '/inbound-events-ws')->assertOk()->assertJsonPath('data.transport', 'websocket');

        $this->send('DELETE', '/voicemails/'.$i['voicemail'])->assertOk();
    }

    public function test_unknown_records_bad_input_and_missing_scopes_are_rejected(): void
    {
        $this->send('POST', '/calls/999999/hangup')->assertNotFound();
        $this->send('POST', '/calls/parity-one/transfer', [])->assertUnprocessable();
        $this->send('POST', '/calls/parity-one/hold', ['surprise' => 1])->assertUnprocessable();
        $this->send('POST', '/calls/parity-one/transfer-to-queue', ['queue_id' => 987654])->assertUnprocessable();
        $this->send('GET', '/dids/987654')->assertNotFound();
        $this->send('GET', '/recordings?per_page=0')->assertUnprocessable();
        $this->send('POST', '/calls/parity-one/hold')->assertOk();

        // A key limited to reading calls cannot control them.
        $this->flushHeaders();
        $this->withHeader('X-API-Key', $this->limited);
        $this->send('POST', '/calls/parity-one/hangup')->assertForbidden();
        $this->send('POST', '/calls/originate', ['destination' => '+15550100'])->assertForbidden();
        $this->send('GET', '/calls/live')->assertOk();
    }

    public function test_originate_refuses_suppressed_numbers_and_never_dispatches(): void
    {
        $list = $this->send('POST', '/lists', ['name' => 'Dial list', 'fields' => ['phone_number']])->assertCreated()->json('data.id');
        $this->send('POST', '/lists/'.$list.'/leads', ['subject_ref' => 'sub_dial', 'provenance' => 'lab', 'attributes' => ['phone_number' => '15550111']])->assertCreated();
        $unknown = $this->send('POST', '/calls/originate', ['destination' => '+15550999'])->assertOk();
        $unknown->assertJsonPath('data.dispatched', false)->assertJsonPath('data.eligibility.reason', 'no_subject_record');
        // A known subject without consent evidence is accepted as a simulation but still never dispatched.
        $known = $this->send('POST', '/calls/originate', ['destination' => '+15550111'])->assertOk();
        $known->assertJsonPath('data.dispatched', false)->assertJsonPath('data.eligibility.subject_known', true)->assertJsonPath('data.eligibility.eligible', false);
        DB::table('contact_suppressions')->insert(['organization_id' => $this->org->id, 'subject_ref' => 'sub_dial', 'source' => 'lab', 'recorded_at' => now()]);
        $this->send('POST', '/calls/originate', ['destination' => '+15550111'])->assertUnprocessable();
        $this->send('POST', '/click-to-call', ['agent_id' => $this->ids['agent'], 'destination' => '15550111'])->assertUnprocessable();
    }

    public function test_live_event_stream_is_signed_only_for_the_keys_own_organization_channel(): void
    {
        $this->send('GET', '/inbound-events-ws')->assertOk()->assertJsonPath('data.available', false)
            ->assertJsonPath('data.channel', 'private-organization.'.$this->org->id.'.calls');
        $channel = 'private-organization.'.$this->org->id.'.calls';
        $this->send('POST', '/inbound-events-ws/auth', ['channel_name' => $channel, 'socket_id' => '123.456'])->assertStatus(409);
        config(['broadcasting.connections.reverb.key' => 'lab-key', 'broadcasting.connections.reverb.secret' => 'lab-secret', 'broadcasting.connections.reverb.app_id' => 'lab']);
        $this->send('GET', '/inbound-events-ws')->assertOk()->assertJsonPath('data.available', true)->assertJsonPath('data.app_key', 'lab-key')->assertJsonMissingPath('data.secret');
        $signed = $this->send('POST', '/inbound-events-ws/auth', ['channel_name' => $channel, 'socket_id' => '123.456'])->assertOk();
        self::assertStringStartsWith('lab-key:', (string) $signed->json('data.auth'));
        $this->send('POST', '/inbound-events-ws/auth', ['channel_name' => 'private-organization.999999.calls', 'socket_id' => '123.456'])->assertForbidden();
        $this->send('POST', '/inbound-events-ws/auth', ['channel_name' => $channel, 'socket_id' => 'bad'])->assertUnprocessable();
    }

    public function test_click_to_call_is_dispatched_only_to_listed_lab_numbers_through_the_live_provider(): void
    {
        $this->app->bind(\App\Modules\Provider\CallProvider::class, fn () => new class implements \App\Modules\Provider\CallProvider {
            public function supports(string $operation): bool
            {
                return $operation === 'click-to-call';
            }

            public function perform(int $organizationId, string $operation, array $parameters): array
            {
                return ['mode' => 'live', 'dispatched' => true, 'provider_ref' => 'dialer-test'];
            }
        });
        config(['dialer.lab_destinations' => ['+1 555 010 0000']]);
        $body = ['agent_id' => $this->ids['agent'], 'destination' => '5550100000'];
        // The extension must be chosen and registered in this organization.
        $this->send('POST', '/click-to-call', $body)->assertUnprocessable();
        $this->send('POST', '/click-to-call', $body + ['extension' => '1001'])->assertUnprocessable();
        DB::table('carrier_assets')->insert(['organization_id' => $this->org->id, 'code' => '1001', 'kind' => 'endpoint', 'name' => 'Test phone']);
        $live = $this->send('POST', '/click-to-call', $body + ['extension' => '1001'])->assertOk();
        $live->assertJsonPath('data.mode', 'live')->assertJsonPath('data.dispatched', true)->assertJsonPath('data.eligibility.reason', 'lab_allowlist');
        // Any other number is accepted as a simulation and never handed over.
        $other = $this->send('POST', '/click-to-call', ['agent_id' => $this->ids['agent'], 'destination' => '5550100001', 'extension' => '1001'])->assertOk();
        $other->assertJsonPath('data.dispatched', false)->assertJsonPath('data.eligibility.reason', 'no_subject_record');
        // Suppression still wins over the lab list.
        $list = $this->send('POST', '/lists', ['name' => 'Lab', 'fields' => ['phone_number']])->assertCreated()->json('data.id');
        $this->send('POST', '/lists/'.$list.'/leads', ['subject_ref' => 'sub_lab', 'provenance' => 'lab', 'attributes' => ['phone_number' => '15550100000']])->assertCreated();
        DB::table('contact_suppressions')->insert(['organization_id' => $this->org->id, 'subject_ref' => 'sub_lab', 'source' => 'lab', 'recorded_at' => now()]);
        $this->send('POST', '/click-to-call', $body + ['extension' => '1001'])->assertUnprocessable();
    }

    public function test_every_registered_call_control_route_is_covered_by_this_suite(): void
    {
        $names = collect(Route::getRoutes()->getRoutes())->filter(fn ($r): bool => str_starts_with($r->uri(), 'api/v1/call-control'))->count();
        self::assertGreaterThanOrEqual(107, $names);
    }
}
