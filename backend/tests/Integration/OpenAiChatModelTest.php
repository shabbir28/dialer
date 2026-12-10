<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Chat\ChatUnavailable;
use App\Modules\Chat\OpenAiChatModel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class OpenAiChatModelTest extends TestCase
{
    private function ask(string $model, mixed $fake): array
    {
        config(['dialer.assistant.key' => 'sk-test', 'dialer.assistant.model' => $model, 'dialer.assistant.base_url' => 'https://api.example.test/v1']);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['api.example.test/*' => $fake]);

        return (new OpenAiChatModel())->complete([['role' => 'user', 'content' => 'hi']], []);
    }

    public function test_it_parses_text_and_tool_calls_and_sets_the_temperature_only_for_models_that_accept_it(): void
    {
        $call = Http::response(['choices' => [['message' => ['content' => null, 'tool_calls' => [
            ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'find_api', 'arguments' => '{"query":"campaign"}']]]]]]]);
        $reply = $this->ask('gpt-4.1', $call);
        $this->assertSame([['id' => 'call_1', 'name' => 'find_api', 'arguments' => ['query' => 'campaign']]], $reply['tool_calls']);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer sk-test') && $r['model'] === 'gpt-4.1' && $r['temperature'] === 0.2);

        $reply = $this->ask('gpt-5.4-mini', Http::response(['choices' => [['message' => ['content' => 'Namaste']]]]));
        $this->assertSame(['content' => 'Namaste', 'tool_calls' => []], $reply);
        Http::assertSent(fn (Request $r) => $r['model'] === 'gpt-5.4-mini' && !isset($r['temperature']));
    }

    public function test_failures_become_plain_messages_without_provider_details(): void
    {
        $cases = [
            [401, ['error' => ['code' => 'invalid_api_key', 'message' => 'Incorrect API key sk-live-secret']], 'rejected'],
            [429, ['error' => ['code' => 'insufficient_quota', 'message' => 'raw']], 'no credits'],
            [429, ['error' => ['code' => 'rate_limit_exceeded', 'message' => 'raw']], 'busy'],
            [404, ['error' => ['code' => 'model_not_found', 'message' => 'raw']], 'not available'],
            [500, ['error' => ['message' => 'raw stack']], 'could not process'],
        ];
        foreach ($cases as [$status, $body, $fragment]) {
            try {
                $this->ask('gpt-4.1', Http::response($body, $status));
                $this->fail('expected a failure for '.$status);
            } catch (ChatUnavailable $failure) {
                $this->assertStringContainsString($fragment, $failure->getMessage());
                $this->assertStringNotContainsString('raw', $failure->getMessage());
                $this->assertStringNotContainsString('sk-live', $failure->getMessage());
            }
        }
        config(['dialer.assistant.key' => '']);
        $this->expectException(ChatUnavailable::class);
        (new OpenAiChatModel())->complete([], []);
    }
}
