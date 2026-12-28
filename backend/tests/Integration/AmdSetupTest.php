<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Amd\AmdyGateway;
use App\Modules\Amd\AmdyReply;
use App\Modules\Amd\HttpAmdyGateway;
use Illuminate\Support\Facades\Http;

final class AmdSetupTest extends WorkspaceTestCase
{
    private const KEY = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

    private function url(int $org, string $suffix = ''): string
    {
        return '/api/v1/organizations/'.$org.'/amd'.$suffix;
    }

    private function fake(AmdyReply $register, AmdyReply $detect): void
    {
        $this->app->bind(AmdyGateway::class, fn () => new class($register, $detect) implements AmdyGateway {
            public function __construct(private AmdyReply $register, private AmdyReply $detect) {}
            public function registerIp(): AmdyReply { return $this->register; }
            public function detect(): AmdyReply { return $this->detect; }
        });
    }

    public function test_without_a_key_the_checks_cannot_run_and_the_key_is_never_shown(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        config(['amdy.api_key' => null, 'amdy.script' => '/nonexistent/amd.py', 'amdy.manager_file' => '/nonexistent/manager.conf', 'amdy.dialplan_file' => '/nonexistent/extensions.conf']);
        $body = $this->getJson($this->url($org->id))->assertOk()->assertJsonPath('data.ready', false)->assertJsonPath('data.steps.0.ok', false)->assertJsonPath('data.steps.1.runnable', false);
        $this->postJson($this->url($org->id, '/checks/register'))->assertStatus(422);
        config(['amdy.api_key' => 'amd_live_0123456789abcdef0123456789abcdef']);
        $this->getJson($this->url($org->id))->assertOk()->assertJsonPath('data.steps.0.ok', true)->assertJsonPath('data.steps.1.runnable', true);
        config(['amdy.api_key' => 'amd_live_short']);
        $this->getJson($this->url($org->id))->assertOk()->assertJsonPath('data.steps.0.ok', false);
        config(['amdy.api_key' => self::KEY]);
        $this->getJson($this->url($org->id))->assertOk()->assertJsonPath('data.steps.0.ok', true)->assertJsonPath('data.steps.1.runnable', true);
        self::assertStringNotContainsString(self::KEY, $this->getJson($this->url($org->id))->getContent());
        self::assertSame(['key', 'register', 'connect', 'script', 'database', 'listener', 'dialplan'], array_column($body->json('data.steps'), 'step'));
    }

    public function test_the_register_step_saves_the_http_status_and_all_seven_steps_make_it_ready(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        $script = tempnam(sys_get_temp_dir(), 'amd');
        $manager = tempnam(sys_get_temp_dir(), 'mgr');
        $plan = tempnam(sys_get_temp_dir(), 'ext');
        config(['amdy.api_key' => self::KEY, 'amdy.script' => $script, 'amdy.manager_file' => $manager, 'amdy.dialplan_file' => $plan]);
        $this->fake(new AmdyReply(true, 200, 'Registered 203.0.113.9.'), new AmdyReply(true, 101, 'The detection stream answered.', 'SILENCE-1.00-0.9900'));
        file_put_contents($manager, "[dialer]\nsecret = x\nread = system,call,agent\nwrite = originate\n");
        file_put_contents($plan, "[dialer-auto]\nexten => _org.,1,NoOp()\n");

        $this->postJson($this->url($org->id, '/checks/register'))->assertOk()->assertJsonPath('data.steps.1.ok', true)->assertJsonPath('data.steps.1.http_status', 200);
        $this->postJson($this->url($org->id, '/checks/connect'))->assertOk()->assertJsonPath('data.steps.2.result', 'SILENCE-1.00-0.9900');
        $body = $this->getJson($this->url($org->id))->assertOk()->assertJsonPath('data.ready', false);
        self::assertSame([true, true, true, true, true, false, false], array_column($body->json('data.steps'), 'ok'));

        // The operator adds "user" to the manager read line and the hook to the auto-dial context: the page sees both from the files.
        file_put_contents($manager, "[dialer]\nread = system,call,agent,user\n");
        file_put_contents($plan, "[dialer-auto]\n same => n,GotoIf(\$[\"\${AMD_ON}\" != \"1\"]?queue)\n same => n,EAGI(amdy-amd.py)\n same => n,UserEvent(AmdMachine,Queue: \${EXTEN})\n");
        $this->getJson($this->url($org->id))->assertOk()->assertJsonPath('data.ready', true)->assertJsonPath('data.steps.5.ok', true)->assertJsonPath('data.steps.6.ok', true);
        array_map('unlink', [$script, $manager, $plan]);
    }

    public function test_amd_is_active_on_every_campaign_and_each_one_can_be_switched(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        $root = '/api/v1/organizations/'.$org->id;
        $one = $this->postJson($root.'/campaigns', ['code' => 'AMD1', 'name' => 'Medicare', 'kind' => 'service'])->assertCreated()->json('data.id');
        $two = $this->postJson($root.'/campaigns', ['code' => 'AMD2', 'name' => 'FE', 'kind' => 'service'])->assertCreated()->json('data.id');
        $this->getJson($this->url($org->id, '/campaigns'))->assertOk()->assertJsonPath('data.0.name', 'FE')->assertJsonPath('data.0.amd_enabled', true)->assertJsonPath('data.1.amd_enabled', true)->assertJsonPath('data.1.machines_today', 0);

        $this->getJson($this->url($org->id, '/campaigns'))->assertJsonPath('data.0.amd_calls', 'auto');
        $this->putJson($this->url($org->id, '/campaigns/'.$one), ['calls' => 'sometimes'])->assertStatus(422);
        $this->putJson($this->url($org->id, '/campaigns/'.$one), [])->assertStatus(422);
        $this->putJson($this->url($org->id, '/campaigns/'.$one), ['calls' => 'both'])->assertOk()->assertJsonPath('data.1.amd_calls', 'both')->assertJsonPath('data.1.amd_enabled', true)->assertJsonPath('data.0.amd_calls', 'auto');
        self::assertTrue(\App\Modules\Dialing\CampaignDialerSettings::amdFor($org->id, $one, 'manual'));
        self::assertTrue(\App\Modules\Dialing\CampaignDialerSettings::amdFor($org->id, $one, 'auto'));
        self::assertFalse(\App\Modules\Dialing\CampaignDialerSettings::amdFor($org->id, $two, 'manual'), 'auto only by default');
        $this->putJson($this->url($org->id, '/campaigns'), ['calls' => 'manual'])->assertOk()->assertJsonPath('data.0.amd_calls', 'manual');
        self::assertFalse(\App\Modules\Dialing\CampaignDialerSettings::amdFor($org->id, $two, 'auto'));
        $this->putJson($this->url($org->id, '/campaigns'), ['calls' => 'auto'])->assertOk();
        $this->putJson($this->url($org->id, '/campaigns/'.$one), ['enabled' => 'no'])->assertStatus(422);
        $this->putJson($this->url($org->id, '/campaigns/'.$one), ['enabled' => false])->assertOk()->assertJsonPath('data.1.amd_enabled', false)->assertJsonPath('data.0.amd_enabled', true);
        self::assertSame(1, \Illuminate\Support\Facades\DB::table('campaign_dialer_settings')->where('campaign_id', $one)->where('amd_enabled', false)->count());
        $this->putJson($this->url($org->id, '/campaigns'), ['enabled' => false])->assertOk()->assertJsonPath('data.0.amd_enabled', false)->assertJsonPath('data.1.amd_enabled', false);
        $this->putJson($this->url($org->id, '/campaigns'), ['enabled' => true])->assertOk()->assertJsonPath('data.0.amd_enabled', true)->assertJsonPath('data.1.amd_enabled', true);
        // Saving the dialer settings of a campaign that had no row yet keeps AMD on.
        $this->putJson($root.'/dialer-settings/'.$two, ['dial_level' => 2, 'dial_timeout' => 30, 'time_zones' => [], 'states' => []])->assertOk()->assertJsonPath('data.amd_enabled', true);
        $this->putJson($this->url($org->id, '/campaigns/'.$two + 9999), ['enabled' => true])->assertNotFound();

        // Machines met today are counted per campaign.
        \Illuminate\Support\Facades\DB::table('auto_dial_attempts')->insert(['organization_id' => $org->id, 'campaign_id' => $one, 'number' => '12092592594', 'outcome' => 'machine', 'disposition' => 'Answering machine', 'created_at' => now()]);
        $this->getJson($this->url($org->id, '/campaigns'))->assertOk()->assertJsonPath('data.1.machines_today', 1);

        // Another workspace's member cannot read or change them.
        [$other] = $this->member();
        $this->asMember($other);
        $this->getJson($this->url($org->id, '/campaigns'))->assertNotFound();
        $this->putJson($this->url($org->id, '/campaigns'), ['enabled' => false])->assertNotFound();
    }

    public function test_the_results_of_auto_and_manual_detection_are_listed_for_testing(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        $root = '/api/v1/organizations/'.$org->id;
        $campaign = $this->postJson($root.'/campaigns', ['code' => 'AMDR', 'name' => 'Medicare', 'kind' => 'service'])->assertCreated()->json('data.id');
        $tracker = app(\App\Modules\CallControl\LiveCallTracker::class);
        $base = ['Event' => 'UserEvent', 'UserEvent' => 'AmdResult'];
        $tracker->handle($base + ['Kind' => 'manual', 'Org' => (string) $org->id, 'Campaign' => (string) $campaign, 'Number' => '12092592594', 'Status' => 'MACHINE', 'Cause' => 'VOICEMAILAMD']);
        $tracker->handle($base + ['Kind' => 'auto', 'Queue' => 'org'.$org->id.'support', 'Campaign' => (string) $campaign, 'Number' => '12566894487', 'Status' => 'HUMAN', 'Cause' => 'HUMAN']);
        $tracker->handle($base + ['Kind' => 'manual', 'Org' => (string) $org->id, 'Number' => '12059478503', 'Status' => 'UNSURE', 'Cause' => 'SILENCEAMD-800-00000']);
        // Not decisions: a made-up kind or status, an unknown workspace, a missing workspace.
        $tracker->handle($base + ['Kind' => 'other', 'Org' => (string) $org->id, 'Status' => 'HUMAN']);
        $tracker->handle($base + ['Kind' => 'manual', 'Org' => (string) $org->id, 'Status' => 'MAYBE']);
        $tracker->handle($base + ['Kind' => 'manual', 'Org' => '999999999', 'Status' => 'HUMAN']);
        $tracker->handle($base + ['Kind' => 'manual', 'Status' => 'HUMAN']);

        $list = $this->getJson($this->url($org->id, '/results'))->assertOk()->assertJsonCount(3, 'data');
        $list->assertJsonPath('data.0.status', 'UNSURE')->assertJsonPath('data.1.kind', 'auto')->assertJsonPath('data.1.status', 'HUMAN')->assertJsonPath('data.1.number', '••••4487')->assertJsonPath('data.1.campaign', 'Medicare')
            ->assertJsonPath('data.2.kind', 'manual')->assertJsonPath('data.2.status', 'MACHINE')->assertJsonPath('data.2.number', '••••2594');
        self::assertStringNotContainsString('2092592594', $list->getContent());
        [$other] = $this->member();
        $this->asMember($other);
        $this->getJson($this->url($org->id, '/results'))->assertNotFound();
    }

    public function test_a_failed_check_is_saved_with_a_plain_reason(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        config(['amdy.api_key' => self::KEY]);
        $this->fake(new AmdyReply(false, 401, 'AMDY rejected the API key. Check AMDY_API_KEY.'), new AmdyReply(false, 0, 'AMDY closed the stream (1008): this server\'s IP is not registered. Run step 2 first.'));
        $this->postJson($this->url($org->id, '/checks/register'))->assertOk()->assertJsonPath('data.steps.1.ok', false)->assertJsonPath('data.steps.1.http_status', 401);
        $this->postJson($this->url($org->id, '/checks/connect'))->assertOk()->assertJsonPath('data.steps.2.ok', false);
        $this->postJson($this->url($org->id, '/checks/other'))->assertNotFound();
    }

    public function test_one_workspace_cannot_read_or_run_another_workspaces_checks(): void
    {
        [$actor, $org] = $this->member();
        [, $foreign] = $this->member();
        $this->asMember($actor);
        config(['amdy.api_key' => self::KEY]);
        $this->getJson($this->url($foreign->id))->assertNotFound();
        $this->postJson($this->url($foreign->id, '/checks/register'))->assertNotFound();
    }

    public function test_the_gateway_reads_the_registration_answer(): void
    {
        $gateway = new HttpAmdyGateway(self::KEY, 'https://app.amdy.test', 'api.amdy.test', 2443);
        Http::fake(['app.amdy.test/*' => Http::sequence()
            ->push(['ok' => true, 'ip' => '203.0.113.9', 'registered' => ['ip' => '203.0.113.9', 'status' => 'registered']], 200)
            ->push(['ok' => true, 'ip' => '203.0.113.9', 'registered' => ['status' => 'already_registered']], 200)
            ->push(['error' => 'bad'], 401)->push(['error' => 'inactive'], 403)->push(['hint' => 'x'], 502)]);
        $first = $gateway->registerIp();
        self::assertTrue($first->ok);
        self::assertSame(200, $first->status);
        self::assertStringContainsString('203.0.113.9', $first->message);
        self::assertStringContainsString('already registered', $gateway->registerIp()->message);
        self::assertSame([401, false], [$gateway->registerIp()->status, false]);
        $inactive = $gateway->registerIp();
        self::assertSame(403, $inactive->status);
        self::assertStringContainsString('inactive', $inactive->message);
        self::assertSame(502, $gateway->registerIp()->status);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer '.self::KEY) && $request->url() === 'https://app.amdy.test/api/v1/ips/register' && !isset($request->data()['ip']));
    }

    public function test_the_gateway_reports_an_unreachable_service_without_the_key(): void
    {
        $gateway = new HttpAmdyGateway(self::KEY, 'https://app.amdy.test', 'api.amdy.test', 2443);
        Http::fake(fn () => throw new \GuzzleHttp\Exception\ConnectException('down', new \GuzzleHttp\Psr7\Request('POST', 'https://app.amdy.test')));
        $down = $gateway->registerIp();
        self::assertFalse($down->ok);
        self::assertSame(0, $down->status);
        self::assertStringNotContainsString(self::KEY, $down->message);
    }
}
