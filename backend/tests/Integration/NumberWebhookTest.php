<?php

declare(strict_types=1);

namespace Tests\Integration;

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
}
