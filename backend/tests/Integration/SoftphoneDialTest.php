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

    private function desk(Organization $org, string $number, array $fields = []): ConfigurationRecord
    {
        $code = 'EXT-'.$number;
        DB::table('carrier_assets')->insert(['organization_id' => $org->id, 'code' => $code, 'kind' => 'endpoint', 'name' => $code]);
        return ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'extension-profiles', 'name' => $code, 'version' => 1,
            'fields' => [...$fields, 'number' => $number, 'asset_code' => $code] + ['softphone' => 'Yes', 'status' => 'Active']]);
    }

    public function test_switching_extensions_is_atomic_scoped_and_used_for_the_next_simulation(): void
    {
        $url = '/api/v1/organizations/'.$this->org->id.'/softphone/extension';
        $first = $this->desk($this->org, '1001', ['assigned_user_id' => $this->user->id]);
        $second = $this->desk($this->org, '1002');
        $other = User::create(['name' => 'Other', 'email' => Str::uuid().'@example.test', 'password' => Str::random(40), 'platform_role' => 'agent']);
        $this->org->members()->attach($other, ['role' => 'viewer']);
        $occupied = $this->desk($this->org, '1003', ['assigned_user_id' => $other->id]);
        $off = $this->desk($this->org, '1004', ['softphone' => 'No']);
        $foreign = $this->desk(Organization::create(['name' => (string) Str::uuid()]), '1002');
        $switch = fn ($id, $previous) => $this->putJson($url, ['extension_id' => $id, 'previous_id' => $previous]);
        $inactive = $this->desk($this->org, '1005', ['status' => 'Inactive']);
        $this->getJson($url.'s')->assertOk()->assertJsonCount(4, 'data')->assertJsonMissing(['id' => $foreign->id])
            ->assertJsonMissing(['id' => $inactive->id]);
        $switch($inactive->id, $first->id)->assertNotFound();
        $switch($occupied->id, $first->id)->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.extension.id', $occupied->id);
        self::assertSame($other->id, $occupied->refresh()->fields['assigned_user_id']);
        $file = tempnam(sys_get_temp_dir(), 'sa-line');
        try {
            config(['dialer.softphone.secret' => 'synthetic-test-key', 'dialer.softphone.endpoints_file' => $file, 'dialer.call_provider' => 'asterisk']);
            $this->getJson(dirname($url).'/webrtc')->assertOk()->assertJsonPath('data.extension', '1003')
                ->assertJsonPath('data.username', 'sa-'.$this->org->id.'-'.$this->user->id.'-1003');
            self::assertStringNotContainsString('[1003]', file_get_contents($file));
        } finally {
            config(['dialer.call_provider' => 'mock']);
            unlink($file);
        }
        $switch($off->id, $occupied->id)->assertOk();
        $switch($foreign->id, $first->id)->assertNotFound();
        $switch($second->id, null)->assertConflict();
        self::assertSame($this->user->id, $first->refresh()->fields['assigned_user_id']);
        $switch($second->id, $off->id)->assertOk()->assertJsonPath('data.id', $second->id);
        $switch($second->id, $off->id)->assertOk();
        self::assertSame(1, $second->refresh()->version);
        $this->getJson($url)->assertOk()->assertJsonPath('data.extension.number', '1002');
        self::assertSame($this->user->id, $first->refresh()->fields['assigned_user_id']);
        self::assertArrayNotHasKey('assigned_user_id', $second->fields);
        $this->postJson(dirname($url).'/dial', ['destination' => '+15550100000', 'expected_extension' => '1001'])->assertConflict();
        $this->dial('+15550100000')->assertOk()->assertJsonPath('data.extension', '1002')->assertJsonPath('data.dispatched', false);
        $this->org->members()->updateExistingPivot($this->user->id, ['role' => 'viewer']);
        $switch($first->id, $second->id)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->actingAs($other->refresh(), 'web')->withSession(['identity.version' => $other->session_version, 'identity.expires_at' => now()->addHour()->timestamp]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.extension.id', $occupied->id);
        $this->getJson($url.'s')->assertForbidden();
        $switch($off->id, $occupied->id)->assertForbidden();
    }

    public function test_published_campaign_options_restrict_manual_dialing_for_assigned_members(): void
    {
        $role = \App\Modules\Identity\PlatformRole::create(['name' => 'Desk '.Str::random(6), 'name_key' => Str::random(12)]);
        $member = User::create(['name' => 'Assigned', 'email' => Str::uuid().'@example.test', 'password' => Str::random(40), 'platform_role' => 'custom', 'platform_role_id' => $role->id])->refresh();
        $this->org->members()->attach($member, ['role' => 'owner']);
        $this->desk($this->org, '1001', ['assigned_user_id' => $member->id]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($member, 'web')->withSession(['identity.version' => $member->session_version, 'identity.expires_at' => now()->addHour()->timestamp]);

        // Not assigned to any campaign: behaviour is unchanged.
        $this->dial('+15550100000')->assertOk()->assertJsonPath('data.dispatched', false);

        $campaign = DB::table('campaigns')->insertGetId(['organization_id' => $this->org->id, 'code' => 'RESTRICT', 'name' => 'Restricted', 'kind' => 'outreach',
            'current_version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $version = DB::table('campaign_configuration_versions')->insertGetId(['registry_id' => $campaign, 'version' => 1, 'base_version' => 0, 'desired_state' => 'active',
            'rollback_plan' => 'none', 'review_state' => 'published', 'author_id' => $this->user->id, 'created_at' => now(), 'updated_at' => now()]);
        $options = fn (array $values) => DB::table('campaign_version_options')->updateOrInsert(['version_id' => $version], ['options' => json_encode((object) $values)]);
        DB::table('campaign_assignments')->insert(['organization_id' => $this->org->id, 'user_id' => $member->id, 'campaign_id' => $campaign, 'created_at' => now()]);

        // Approved numbers only: a number with no consented lead record is refused instead of simulated.
        $options(['approved_manual_only' => true]);
        $this->dial('+15550100000')->assertForbidden();

        // Manual dialing denied outright.
        $options(['permit_manual' => 'Deny']);
        $this->dial('+15550100000')->assertForbidden();

        // Allowed again once the published options no longer restrict it.
        $options(['permit_manual' => 'Allow']);
        $this->dial('+15550100000')->assertOk();
    }

    public function test_custom_role_members_and_portal_agents_can_dial_from_their_own_extension(): void
    {
        $this->assignExtension();
        $role = \App\Modules\Identity\PlatformRole::create(['name' => 'Desk '.Str::random(6), 'name_key' => Str::random(12)]);
        $this->user->update(['platform_role' => 'custom', 'platform_role_id' => $role->id]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->user->refresh(), 'web')->withSession(['identity.version' => $this->user->session_version, 'identity.expires_at' => now()->addHour()->timestamp]);
        $this->dial('+15550100000')->assertOk()->assertJsonPath('data.extension', '1001');

        $this->user->update(['platform_role' => 'agent', 'platform_role_id' => null]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->user->refresh(), 'web')->withSession(['identity.version' => $this->user->session_version, 'identity.expires_at' => now()->addHour()->timestamp]);
        // Portal agents dial from their own extension too; the lab allowlist still keeps the call simulated for other numbers.
        $this->dial('+15550100000')->assertOk()->assertJsonPath('data.extension', '1001')->assertJsonPath('data.dispatched', false);
    }

    public function test_pausing_persists_and_prevents_new_calls_until_resumed(): void
    {
        $base = '/api/v1/organizations/'.$this->org->id.'/softphone';
        $this->assignExtension();
        $this->putJson($base.'/presence', ['paused' => 'yes'])->assertUnprocessable();
        $this->putJson($base.'/presence', ['paused' => true])->assertOk()->assertJsonPath('data.paused', true);
        $this->getJson($base.'/extension')->assertOk()->assertJsonPath('data.paused', true);
        $this->getJson($base.'/webrtc')->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.password', null);
        $this->dial('+15550100000')->assertConflict();
        self::assertSame(0, DB::table('call_control_actions')->where('organization_id', $this->org->id)->count());
        $this->putJson($base.'/presence', ['paused' => false])->assertOk()->assertJsonPath('data.paused', false);
        $this->dial('+15550100000')->assertOk()->assertJsonPath('data.dispatched', false);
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
        // A number on no list is still dialed by hand (live), as long as it is not on the DNC list or the blacklist.
        $this->dial('+15550199999')->assertOk()->assertJsonPath('data.mode', 'live')->assertJsonPath('data.dispatched', true)
            ->assertJsonPath('data.eligibility.reason', 'manual_unlisted');
        \Illuminate\Support\Facades\DB::table('dnc_numbers')->insert(['organization_id' => $this->org->id, 'campaign_id' => null, 'phone' => '15550188888', 'created_at' => now()]);
        $this->dial('+15550188888')->assertUnprocessable();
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
        $written = str_replace("\r", '', (string) file_get_contents($file));
        self::assertSame(3, substr_count($written, '[1001]'), 'the endpoint is written once, not on every request');
        self::assertStringContainsString('password='.$expected, $written);
        self::assertStringContainsString(str_replace("\r", '', "
allow=ulaw,alaw
"), $written, 'only codecs the call server can bridge to the carrier are offered');
        self::assertStringNotContainsString('opus', $written);

        config(['dialer.softphone.reserved' => ['1001']]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.password', null);
        unlink($file);
    }

    public function test_the_browser_phone_stays_available_while_the_member_is_paused(): void
    {
        $url = '/api/v1/organizations/'.$this->org->id.'/softphone/webrtc';
        $file = tempnam(sys_get_temp_dir(), 'ep');
        config(['dialer.softphone.secret' => 'synthetic-webrtc-secret', 'dialer.softphone.endpoints_file' => $file, 'dialer.call_provider' => 'asterisk']);
        $this->assignExtension();
        DB::table('organization_memberships')->where('organization_id', $this->org->id)->where('user_id', $this->user->id)->update(['agent_paused' => true]);

        $this->getJson($url)->assertOk()->assertJsonPath('data.available', true)->assertJsonPath('data.username', '1001');
        unlink($file);
    }
}
