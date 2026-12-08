<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Agents\ExtensionRouting;
use App\Modules\Voice\DatabaseVoiceCatalog;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\Crypt;

final class NumberWebhookTest extends WorkspaceTestCase
{
    public function test_a_number_can_route_to_a_voice_webhook_and_its_secret_never_leaves_the_server(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        $url = "/api/v1/organizations/{$org->id}/inbound/destinations";
        $webhook = ['active' => true, 'route_type' => 'webhook', 'voice_url' => 'https://hooks.example.org/voice', 'voice_method' => 'POST',
            'voice_fallback_url' => 'https://hooks.example.org/backup', 'voice_secret' => 'signing-secret-1', 'voice_timeout_ms' => 8000];
        $body = ['code' => 'did_12054600275', 'kind' => 'did', 'name' => 'Main line'];

        $this->getJson("/api/v1/organizations/{$org->id}/inbound/number-routing-options")->assertOk()->assertJsonMissingPath('data.webhook');
        $this->postJson($url, [...$body, 'settings' => [...$webhook, 'voice_url' => 'http://hooks.example.org/voice']])->assertUnprocessable()
            ->assertJsonValidationErrors('settings.voice_url', 'error.details');
        $this->postJson($url, [...$body, 'settings' => [...$webhook, 'voice_url' => 'https://127.0.0.1/voice']])->assertUnprocessable();
        $this->postJson($url, [...$body, 'settings' => [...$webhook, 'voice_url' => 'https://10.0.0.5/voice']])->assertUnprocessable();
        $this->postJson($url, [...$body, 'settings' => [...$webhook, 'voice_url' => 'https://localhost/voice']])->assertUnprocessable();
        $this->postJson($url, [...$body, 'settings' => [...$webhook, 'voice_url' => 'https://user:pass@hooks.example.org/voice']])->assertUnprocessable();
        $this->postJson($url, [...$body, 'settings' => [...$webhook, 'voice_fallback_url' => 'ftp://hooks.example.org/x']])->assertUnprocessable();
        $this->postJson($url, [...$body, 'settings' => [...$webhook, 'voice_method' => 'DELETE']])->assertUnprocessable();
        $this->postJson($url, [...$body, 'settings' => [...$webhook, 'voice_timeout_ms' => 10]])->assertUnprocessable();
        $this->postJson($url, [...$body, 'settings' => [...$webhook, 'route_id' => 4]])->assertUnprocessable();
        $missing = $webhook;
        unset($missing['voice_url']);
        $this->postJson($url, [...$body, 'settings' => $missing])->assertUnprocessable();
        $this->postJson($url, [...$body, 'settings' => ['route_type' => 'queue', 'route_id' => 1, 'voice_url' => 'https://hooks.example.org/voice']])
            ->assertUnprocessable();

        $id = $this->postJson($url, [...$body, 'settings' => $webhook])->assertCreated()->json('data.id');
        $stored = ConfigurationRecord::where('organization_id', $org->id)->where('kind', 'did-preferences')->where('name', (string) $id)->firstOrFail();
        self::assertNotSame('signing-secret-1', $stored->fields['voice_secret']);
        self::assertSame('signing-secret-1', Crypt::decryptString($stored->fields['voice_secret']));

        $read = $this->getJson($url.'/'.$id.'/settings')->assertOk()->assertJsonPath('data.settings.voice_url', 'https://hooks.example.org/voice')
            ->assertJsonPath('data.settings.voice_secret_set', true)->assertJsonMissingPath('data.settings.voice_secret');
        $this->getJson($url.'?with_settings=1')->assertOk()->assertJsonPath('data.0.settings.voice_secret_set', true)
            ->assertJsonMissingPath('data.0.settings.voice_secret');

        // Saving what was read keeps the saved secret; a new value replaces it; leaving the route clears it.
        $kept = [...$read->json('data.settings'), 'voice_timeout_ms' => 5000];
        $this->putJson($url.'/'.$id.'/settings', ['expected_version' => 1, 'settings' => $kept])->assertOk()
            ->assertJsonPath('data.settings.voice_secret_set', true);
        $record = fn () => ConfigurationRecord::where('organization_id', $org->id)->where('kind', 'did-preferences')->where('name', (string) $id)->firstOrFail()->fields;
        self::assertSame('signing-secret-1', Crypt::decryptString($record()['voice_secret']));
        $this->putJson($url.'/'.$id.'/settings', ['expected_version' => 2, 'settings' => [...$kept, 'voice_secret' => 'second-secret']])->assertOk();
        self::assertSame('second-secret', Crypt::decryptString($record()['voice_secret']));
        $without = $kept;
        unset($without['voice_secret_set']);
        $this->putJson($url.'/'.$id.'/settings', ['expected_version' => 3, 'settings' => $without])->assertOk()
            ->assertJsonPath('data.settings.voice_secret_set', null);
        self::assertArrayNotHasKey('voice_secret', $record());
    }

    public function test_the_webhook_settings_are_scoped_to_the_organization(): void
    {
        [$actor, $org] = $this->member();
        [$outsider] = $this->member();
        $this->asMember($actor);
        $url = "/api/v1/organizations/{$org->id}/inbound/destinations";
        $id = $this->postJson($url, ['code' => 'did_12054600276', 'kind' => 'did', 'name' => 'Second line',
            'settings' => ['route_type' => 'webhook', 'voice_url' => 'https://hooks.example.org/voice', 'voice_secret' => 'abc']])->assertCreated()->json('data.id');
        $this->asMember($outsider);
        $this->getJson($url.'/'.$id.'/settings')->assertNotFound();
    }

    public function test_an_approved_webhook_number_is_handed_to_the_call_server_and_looked_up_with_its_secret(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        $routes = tempnam(sys_get_temp_dir(), 'r');
        config(['dialer.softphone.did_routes_file' => $routes, 'dialer.voice.agi' => '127.0.0.1:4574']);
        $url = "/api/v1/organizations/{$org->id}/inbound/destinations";
        $settings = ['route_type' => 'webhook', 'voice_url' => 'https://hooks.example.org/voice', 'voice_secret' => 'signing-secret-1', 'voice_timeout_ms' => 6000];
        $id = $this->postJson($url, ['code' => 'did_12054600275', 'kind' => 'did', 'name' => 'Main line', 'settings' => $settings])->assertCreated()->json('data.id');
        $catalog = new DatabaseVoiceCatalog();

        // A draft number is not routed.
        self::assertStringNotContainsString('AGI(', (string) file_get_contents($routes));
        self::assertNull($catalog->route('2054600275'));

        $this->postJson($url.'/'.$id.'/approval')->assertOk();
        $dialplan = (string) file_get_contents($routes);
        self::assertStringContainsString('exten => 2054600275,1,NoOp(', $dialplan);
        self::assertStringContainsString('AGI(agi://127.0.0.1:4574,2054600275)', $dialplan);
        self::assertStringContainsString('exten => +12054600275,1,Goto(2054600275,1)', $dialplan);

        foreach (['2054600275', '12054600275', '+1 (205) 460-0275'] as $dialed) {
            $route = $catalog->route($dialed);
            self::assertSame($org->id, $route->organizationId);
            self::assertSame('https://hooks.example.org/voice', $route->url);
            self::assertSame('signing-secret-1', $route->secret);
            self::assertSame(6000, $route->timeoutMs);
        }
        self::assertNull($catalog->route('2054600276'));
        self::assertTrue($catalog->queue($org->id, 'support') === 'org'.$org->id.'support');

        // Switching the number off, or to another route, takes it out of the dialplan.
        $this->putJson($url.'/'.$id.'/settings', ['expected_version' => 1, 'settings' => [...$settings, 'active' => false]])->assertOk();
        self::assertStringNotContainsString('AGI(', (string) file_get_contents($routes));
        self::assertNull($catalog->route('2054600275'));
        $this->putJson($url.'/'.$id.'/settings', ['expected_version' => 2, 'settings' => ['active' => true]])->assertOk();
        self::assertNull($catalog->route('2054600275'));
        unlink($routes);
    }

    public function test_a_webhook_number_beats_an_extension_that_shares_its_caller_id(): void
    {
        [$actor, $org] = $this->member();
        $this->asMember($actor);
        $routes = tempnam(sys_get_temp_dir(), 'r');
        config(['dialer.softphone.did_routes_file' => $routes, 'dialer.voice.agi' => '127.0.0.1:4574']);
        $extension = new ConfigurationRecord();
        $extension->organization_id = $org->id;
        $extension->kind = 'extension-profiles';
        $extension->name = 'Agent';
        $extension->version = 1;
        $extension->fields = ['number' => '1001', 'status' => 'Active', 'softphone' => 'No', 'caller_id' => '2054600275'];
        $extension->save();
        $url = "/api/v1/organizations/{$org->id}/inbound/destinations";
        $id = $this->postJson($url, ['code' => 'did_2054600275', 'kind' => 'did', 'name' => 'Main line',
            'settings' => ['route_type' => 'webhook', 'voice_url' => 'https://hooks.example.org/voice']])->assertCreated()->json('data.id');
        $this->postJson($url.'/'.$id.'/approval')->assertOk();
        $dialplan = (string) file_get_contents($routes);
        self::assertStringContainsString('AGI(agi://127.0.0.1:4574,2054600275)', $dialplan);
        self::assertStringNotContainsString('Dial(PJSIP/1001', $dialplan);
        unlink($routes);
    }
}
