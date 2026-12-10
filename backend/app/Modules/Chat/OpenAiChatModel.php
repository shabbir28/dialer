<?php

declare(strict_types=1);

namespace App\Modules\Chat;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class OpenAiChatModel implements ChatModel
{
    public function configured(): bool
    {
        return (string) config('dialer.assistant.key') !== '';
    }

    public function complete(array $messages, array $tools): array
    {
        if (!$this->configured()) {
            throw new ChatUnavailable('The AI assistant is not set up yet. Ask your administrator to add the OpenAI key on the server.');
        }
        try {
            $response = Http::withToken((string) config('dialer.assistant.key'))->acceptJson()
                ->timeout((int) config('dialer.assistant.timeout'))
                ->post(config('dialer.assistant.base_url').'/chat/completions', [
                    'model' => config('dialer.assistant.model'), 'messages' => $messages, 'tools' => $tools,
                    'tool_choice' => 'auto', 'temperature' => 0.2,
                ]);
        } catch (Throwable $failure) {
            Log::warning('assistant.model_unreachable', ['reason' => class_basename($failure)]);
            throw new ChatUnavailable('The AI service did not answer in time. Please try again.');
        }
        if (!$response->successful()) {
            Log::warning('assistant.model_rejected', ['status' => $response->status()]);
            throw new ChatUnavailable($response->status() === 401
                ? 'The AI key on the server was rejected. Ask your administrator to check it.'
                : 'The AI service could not process the request. Please try again.');
        }
        $message = $response->json('choices.0.message');
        if (!is_array($message)) {
            throw new ChatUnavailable('The AI service returned an unexpected answer.');
        }
        $calls = [];
        foreach ($message['tool_calls'] ?? [] as $call) {
            $arguments = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);
            $calls[] = ['id' => (string) ($call['id'] ?? ''), 'name' => (string) ($call['function']['name'] ?? ''), 'arguments' => is_array($arguments) ? $arguments : []];
        }

        return ['content' => isset($message['content']) ? (string) $message['content'] : null, 'tool_calls' => $calls];
    }
}
