<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Provider\ProviderRead;
use App\Modules\Provider\ProviderUnavailable;
use Illuminate\Support\Facades\DB;

final class MonitoringTest extends WorkspaceTestCase
{
    public function test_realtime_report_distinguishes_workspace_samples_and_filters_by_organization_and_freshness(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-04T12:00:00Z'));
        [$actor, $org] = $this->member();
        [, $other] = $this->member();
        $this->asMember($actor);
        $path = '/api/v1/organizations/'.$org->id.'/monitoring/report';
        $this->getJson($path)->assertOk()->assertJsonPath('data.source', 'service-desk')
            ->assertJsonPath('data.attempts', 4)->assertJsonCount(2, 'data.calls')
            ->assertJsonPath('data.calls.0.customer_number', '+1555 ••• 0121')->assertJsonPath('data.calls.0.hung_up_by', null)
            ->assertJsonCount(2, 'data.recent_calls')->assertJsonPath('data.recent_calls.0.hung_up_by', 'agent')
            ->assertJsonPath('data.recent_calls.1.hung_up_by', 'customer');
        $this->getJson($path.'?source=workspace')->assertOk()->assertJsonPath('data.source', 'workspace')
            ->assertJsonCount(0, 'data.calls')->assertJsonCount(0, 'data.samples');
        $this->getJson($path.'?source=invalid')->assertUnprocessable();
        $this->getJson('/api/v1/organizations/'.$other->id.'/monitoring/report')->assertNotFound();

        foreach ([$org->id => 'Sample operator', $other->id => 'Foreign operator'] as $id => $name) {
            DB::table('agent_registrations')->insert(['organization_id' => $id, 'name' => $name,
                'provider_id' => 'fixture-operator', 'state' => 'available', 'observed_at' => now()->subSeconds(20)]);
        }
        foreach ([['Queued fixture', 1], ['Old fixture', 5]] as [$name, $age]) {
            $started = now()->subMinutes($age);
            $id = DB::table('call_records')->insertGetId(['organization_id' => $org->id,
                'correlation_id' => $name, 'state' => 'active', 'direction' => 'inbound', 'queue_code' => 'support',
                'started_at' => $started, 'last_event_at' => $started, 'leg_count' => 1, 'has_gaps' => false]);
            DB::table('call_legs')->insert(['call_id' => $id, 'leg_ref' => 'fixture', 'state' => 'active', 'started_at' => $started]);
        }
        foreach ([['Ended fixture', 5, 'customer'], ['Expired fixture', 40, 'agent']] as [$name, $endedAgo, $party]) {
            DB::table('call_records')->insert(['organization_id' => $org->id, 'correlation_id' => $name, 'state' => 'completed',
                'direction' => 'outbound', 'started_at' => now()->subMinutes($endedAgo + 2), 'ended_at' => now()->subMinutes($endedAgo),
                'last_event_at' => now()->subMinutes($endedAgo), 'leg_count' => 1, 'has_gaps' => false,
                'customer_number' => '+15550100177', 'hangup_party' => $party]);
        }
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data.recent_calls')
            ->assertJsonPath('data.recent_calls.0.hung_up_by', 'customer')
            ->assertJsonPath('data.recent_calls.0.customer_number', '+1555 ••• 0177')
            ->assertJsonPath('data.recent_calls.0.seconds', 120)->assertDontSee('+15550100177');
        DB::table('call_records')->whereIn('correlation_id', ['Ended fixture', 'Expired fixture'])->delete();
        $this->getJson($path)->assertOk()->assertJsonPath('data.source', 'workspace')->assertJsonPath('data.attempts', 2)
            ->assertJsonCount(1, 'data.calls')->assertJsonPath('data.calls.0.state', 'Waiting')
            ->assertJsonPath('data.calls.0.queue', 'support')->assertJsonPath('data.samples.11.channels', 1)
            ->assertJsonPath('data.samples.11.attempts', 2)
            ->assertJsonCount(1, 'data.agents')->assertJsonPath('data.agents.0.name', 'Sample operator')
            ->assertJsonPath('data.agents.0.state', 'Ready')->assertJsonPath('data.abandoned', null);
    }

    public function test_normalizes_reordered_and_duplicate_events_and_marks_old_provider_samples_stale(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-03T12:00:00Z'));
        [$actor, $organization] = $this->member();
        $this->asMember($actor);
        $path = '/api/v1/organizations/'.$organization->id;
        $replay = $path.'/calls/fixture-replays';
        $this->postJson($replay, ['scenario' => 'partial'])->assertOk();
        $this->postJson($replay, ['scenario' => 'recovered'])->assertOk();
        $this->postJson($replay, ['scenario' => 'recovered'])->assertOk();
        $data = $this->getJson($path.'/monitoring/snapshot')->assertOk()
            ->assertJsonPath('data.version', 1)->assertJsonPath('data.organization_id', $organization->id)
            ->assertJsonPath('data.provider.state', 'stale')->assertJsonCount(2, 'data.events')->json('data');
        self::assertSame(['ended', 'started'],array_column($data['events'],'state'));
        self::assertCount(2,array_unique(array_column($data['events'],'event_id')));
        self::assertSame(['stale','stale'],array_column($data['provider']['infrastructure'],'freshness'));
    }

    public function test_disconnected_provider_is_explicit_and_scope_is_required(): void
    {
        [$actor, $organization] = $this->member('viewer','auditor');
        [, $foreign] = $this->member();
        $this->asMember($actor);
        $this->mock(ProviderRead::class)->shouldReceive('snapshot')->once()->andThrow(new ProviderUnavailable());
        $this->getJson('/api/v1/organizations/'.$organization->id.'/monitoring/snapshot')->assertOk()
            ->assertJsonPath('data.provider.state','disconnected')->assertJsonPath('data.provider.observed_at',null)
            ->assertJsonCount(0,'data.provider.infrastructure');
        $base='/api/v1/organizations/'.$foreign->id.'/monitoring';
        $this->getJson($base.'/snapshot')->assertNotFound();
        $this->postJson($base.'/subscriptions',['channel_name'=>'private-monitoring.foreign','socket_id'=>'1.2'])->assertNotFound();
    }

    public function test_only_current_encrypted_member_sessions_receive_private_refresh_signals(): void
    {
        [$actor, $organization] = $this->member();
        [$outsider] = $this->member();
        $now = now()->timestamp;
        $guardKey = app('auth')->guard('web')->getName();
        $insert = function ($user, int $expires, int $version, int $activity, bool $corrupt = false) use ($guardKey): string {
            $id = \Illuminate\Support\Str::random(40);
            $state = [$guardKey => $user->id, 'identity' => ['version' => $version, 'expires_at' => $expires]];
            $serialized = config('session.serialization', 'php') === 'json' ? json_encode($state, JSON_THROW_ON_ERROR) : serialize($state);
            $payload = $corrupt ? 'invalid' : base64_encode(\Illuminate\Support\Facades\Crypt::encrypt($serialized));
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'payload' => $payload, 'last_activity' => $activity]);
            return $id;
        };

        $valid = $insert($actor, $now + 300, $actor->session_version, $now);
        $insert($actor, $now - 1, $actor->session_version, $now);
        $insert($actor, $now + 300, $actor->session_version + 1, $now);
        $insert($actor, $now + 300, $actor->session_version, $now - 7300);
        $insert($actor, $now + 300, $actor->session_version, $now, true);
        $insert($outsider, $now + 300, $outsider->session_version, $now);
        $recipients = app(\App\Modules\Monitoring\MonitoringRecipients::class);
        self::assertSame([$valid], iterator_to_array($recipients->sessionIds($organization->id), false));

        $actor->forceFill(['active' => false])->save();
        self::assertSame([], iterator_to_array($recipients->sessionIds($organization->id), false));
    }

    public function test_subscription_name_is_bound_to_the_authenticated_session_and_organization(): void
    {
        [$actor,$organization]=$this->member('viewer','auditor');
        $this->asMember($actor);
        config(['broadcasting.connections.reverb.key'=>bin2hex(random_bytes(12)),
            'broadcasting.connections.reverb.secret'=>bin2hex(random_bytes(24)),
            'broadcasting.connections.reverb.app_id'=>bin2hex(random_bytes(8))]);
        $path='/api/v1/organizations/'.$organization->id.'/monitoring';
        $snapshot = $this->getJson($path.'/snapshot')->assertOk();
        $channel = $snapshot->json('data.stream.channel');
        $this->withCredentials()->withUnencryptedCookie('dialer_session', $snapshot->getCookie('dialer_session', false)->getValue());
        $this->postJson($path.'/subscriptions',['channel_name'=>'private-'.$channel,'socket_id'=>'12.34'])
            ->assertOk()->assertJsonStructure(['data'=>['auth'],'meta'=>['request_id']]);
        $this->postJson($path.'/subscriptions',['channel_name'=>'private-'.$channel.'x','socket_id'=>'12.34'])->assertForbidden();
        $this->postJson($path.'/subscriptions',['channel_name'=>'private-'.$channel,'socket_id'=>'invalid'])->assertUnprocessable();
        DB::table('organization_memberships')->where(['user_id'=>$actor->id,'organization_id'=>$organization->id])->delete();
        $this->postJson($path.'/subscriptions',['channel_name'=>'private-'.$channel,'socket_id'=>'12.34'])->assertNotFound();
    }
}
