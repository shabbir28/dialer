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
        config(['amdy.api_key' => null, 'amdy.script' => '/nonexistent/amd.py']);
        $body = $this->getJson($this->url($org->id))->assertOk()->assertJsonPath('data.ready', false)->assertJsonPath('data.steps.0.ok', false)->assertJsonPath('data.steps.1.runnable', false);
        $this->postJson($this->url($org->id, '/checks/register'))->assertStatus(422);
        config(['amdy.api_key' => 'amd_live_0123456789abcdef0123456789abcdef']);
        $this->getJson($this->url($org->id))->assertOk()->assertJsonPath('data.steps.0.ok', true)->assertJsonPath('data.steps.1.runnable', true);
        config(['amdy.api_key' => 'amd_live_short']);
        $this->getJson($this->url($org->id))->assertOk()->assertJsonPath('data.steps.0.ok', false);
        config(['amdy.api_key' => self::KEY]);
        $this->getJson($this->url($org->id))->assertOk()->assertJsonPath('data.steps.0.ok', true)->assertJsonPath('data.steps.1.runnable', true);
        self::assertStringNotContainsString(self::KEY, $this->getJson($this->url($org->id))->getContent());
        self::assertSame(['key', 'register', 'connect', 'script', 'dialplan'], array_column($body->json('data.steps'), 'step'));
    }

    public function test_the_register_step_saves_the_http_status_and_all_five_steps_make_it_ready(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        $script = tempnam(sys_get_temp_dir(), 'amd');
        config(['amdy.api_key' => self::KEY, 'amdy.script' => $script]);
        $this->fake(new AmdyReply(true, 200, 'Registered 203.0.113.9.'), new AmdyReply(true, 101, 'The detection stream answered.', 'SILENCE-1.00-0.9900'));

        $this->postJson($this->url($org->id, '/checks/register'))->assertOk()->assertJsonPath('data.steps.1.ok', true)->assertJsonPath('data.steps.1.http_status', 200);
        $this->postJson($this->url($org->id, '/checks/connect'))->assertOk()->assertJsonPath('data.steps.2.result', 'SILENCE-1.00-0.9900');
        $this->putJson($this->url($org->id, '/dialplan'), ['confirmed' => 'yes'])->assertStatus(422);
        $this->putJson($this->url($org->id, '/dialplan'), ['confirmed' => true])->assertOk()->assertJsonPath('data.ready', true);
        $this->putJson($this->url($org->id, '/dialplan'), ['confirmed' => false])->assertOk()->assertJsonPath('data.ready', false);
        unlink($script);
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
