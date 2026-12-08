<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use App\Modules\Organizations\Organization;
use App\Modules\Provider\CallProvider;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SoftphoneDialTest extends TestCase
{
    use DatabaseTransactions;

    private Organization $org;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::create(['name' => (string) Str::uuid()]);
        $this->user = User::create(['name' => 'Synthetic', 'email' => Str::uuid().'@example.test', 'password' => Str::random(40), 'platform_role' => 'admin'])->refresh();
        $this->org->members()->attach($this->user, ['role' => 'owner']);
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->user, 'web')->withSession(['identity.version' => $this->user->session_version, 'identity.expires_at' => now()->addHour()->timestamp]);
    }

    private function dial(string $destination): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/organizations/'.$this->org->id.'/softphone/dial', ['destination' => $destination]);
    }

    private function assignExtension(): void
    {
        DB::table('carrier_assets')->insert(['organization_id' => $this->org->id, 'code' => 'EP1', 'kind' => 'endpoint', 'name' => 'Test phone']);
        ConfigurationRecord::forceCreate(['organization_id' => $this->org->id, 'kind' => 'extension-profiles', 'name' => 'Softphone 1001', 'version' => 1,
            'fields' => ['assigned_user_id' => $this->user->id, 'softphone' => 'Yes', 'status' => 'Active', 'number' => '1001', 'asset_code' => 'EP1']]);
    }

    public function test_dialing_needs_an_assigned_extension_and_valid_input(): void
    {
        $this->dial('+15550100000')->assertUnprocessable();
        $this->assignExtension();
        $this->dial('not-a-number')->assertUnprocessable();
        $this->postJson('/api/v1/organizations/'.$this->org->id.'/softphone/dial', ['destination' => '+15550100000', 'extra' => 1])->assertUnprocessable();
    }

    public function test_the_call_is_a_simulation_while_live_calling_is_off(): void
    {
        $this->assignExtension();
        config(['dialer.lab_destinations' => ['+15550100000']]);
        $this->dial('+15550100000')->assertOk()->assertJsonPath('data.mode', 'simulation')->assertJsonPath('data.dispatched', false)
            ->assertJsonPath('data.extension', '1001')->assertJsonPath('data.eligibility.reason', 'lab_allowlist');
        self::assertSame(1, DB::table('call_control_actions')->where('organization_id', $this->org->id)->count());
    }

    public function test_the_call_goes_live_only_for_a_listed_number_and_never_for_a_suppressed_one(): void
    {
        $this->assignExtension();
        $this->app->bind(CallProvider::class, fn () => new class implements CallProvider {
            public function supports(string $operation): bool
            {
                return $operation === 'click-to-call';
            }

            public function perform(int $organizationId, string $operation, array $parameters): array
            {
                return ['mode' => 'live', 'dispatched' => $parameters['extension'] === '1001', 'provider_ref' => 'dialer-test'];
            }
        });
        config(['dialer.lab_destinations' => ['+15550100000']]);
        $this->dial('+15550100000')->assertOk()->assertJsonPath('data.mode', 'live')->assertJsonPath('data.dispatched', true);
        $this->dial('+15550199999')->assertOk()->assertJsonPath('data.mode', 'simulation')->assertJsonPath('data.dispatched', false)
            ->assertJsonPath('data.eligibility.reason', 'no_subject_record');
        $list = \App\Modules\Leads\LeadList::forceCreate(['name' => 'L', 'fields' => [], 'organization_id' => $this->org->id]);
        \App\Modules\Leads\LeadRecord::forceCreate(['organization_id' => $this->org->id, 'list_id' => $list->id, 'subject_ref' => 'sub_x', 'provenance' => 'lab',
            'attributes' => ['phone_number' => '15550100000']]);
        DB::table('contact_suppressions')->insert(['organization_id' => $this->org->id, 'subject_ref' => 'sub_x', 'source' => 'lab', 'recorded_at' => now()]);
        $this->dial('+15550100000')->assertUnprocessable();
    }

    public function test_a_failing_call_server_returns_a_clean_conflict(): void
    {
        $this->assignExtension();
        $this->app->bind(CallProvider::class, fn () => new class implements CallProvider {
            public function supports(string $operation): bool
            {
                return true;
            }

            public function perform(int $organizationId, string $operation, array $parameters): array
            {
                throw new \RuntimeException('secret detail');
            }
        });
        config(['dialer.lab_destinations' => ['+15550100000']]);
        $this->dial('+15550100000')->assertStatus(409)->assertDontSee('secret detail');
    }

    public function test_every_assigned_member_gets_their_own_browser_endpoint_while_live_calling_is_on(): void
    {
        $url = '/api/v1/organizations/'.$this->org->id.'/softphone/webrtc';
        $file = tempnam(sys_get_temp_dir(), 'ep');
        config(['dialer.softphone.secret' => 'synthetic-webrtc-secret', 'dialer.softphone.endpoints_file' => $file, 'dialer.call_provider' => 'mock']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.password', null);

        $this->assignExtension();
        $this->getJson($url)->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.password', null);
        self::assertSame('', (string) file_get_contents($file));

        config(['dialer.call_provider' => 'asterisk']);
        $expected = substr(hash_hmac('sha256', 'softphone:1001', 'synthetic-webrtc-secret'), 0, 32);
        $this->getJson($url)->assertOk()->assertJsonPath('data.available', true)->assertJsonPath('data.username', '1001')
            ->assertJsonPath('data.password', $expected)->assertHeader('Cache-Control', 'no-store, private');
        $existing = str_replace("\r", '', (string) file_get_contents($file));
        file_put_contents($file, str_replace("\n", "\r\n", $existing));
        $this->getJson($url)->assertOk();
        $written = (string) file_get_contents($file);
        self::assertSame(3, substr_count($written, '[1001]'), 'the endpoint is written once, not on every request');
        self::assertStringContainsString('password='.$expected, $written);
        self::assertStringContainsString("
allow=ulaw,alaw
", $written, 'only codecs the call server can bridge to the carrier are offered');
        self::assertStringNotContainsString('opus', $written);

        config(['dialer.softphone.reserved' => ['1001']]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.password', null);
        unlink($file);
    }
}
