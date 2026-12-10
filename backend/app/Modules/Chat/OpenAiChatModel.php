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
        $model = (string) config('dialer.assistant.model');
        // GPT-5 and o-series models only accept their default temperature; the 4.x models are steadier with a low one.
        $options = preg_match('/^(gpt-5|o\d)/', $model) === 1 ? [] : ['temperature' => 0.2];
        if ((string) config('dialer.assistant.reasoning') !== '') {
            $options['reasoning_effort'] = (string) config('dialer.assistant.reasoning');
        }
        try {
            $response = Http::withToken((string) config('dialer.assistant.key'))->acceptJson()
                ->timeout((int) config('dialer.assistant.timeout'))
                ->retry(2, 600, fn ($e) => $e instanceof \Illuminate\Http\Client\ConnectionException || ($e instanceof \Illuminate\Http\Client\RequestException && $e->response->status() === 503), false)
                ->post(config('dialer.assistant.base_url').'/chat/completions', [
                    'model' => $model, 'messages' => $messages, 'tools' => $tools, 'tool_choice' => 'auto',
                ] + $options);
        } catch (Throwable $failure) {
            Log::warning('assistant.model_unreachable', ['reason' => class_basename($failure)]);
            throw new ChatUnavailable('The AI service did not answer in time. Please try again.');
        }
        if (!$response->successful()) {
            $code = (string) $response->json('error.code');
            Log::warning('assistant.model_rejected', ['status' => $response->status(), 'code' => $code]);
            throw new ChatUnavailable(match (true) {
                $response->status() === 401 => 'The AI key on the server was rejected. Ask your administrator to check it.',
                $code === 'insufficient_quota' => 'The OpenAI account has no credits left. Ask your administrator to add credits, then try again.',
                $code === 'model_not_found' || $response->status() === 404 => 'The configured AI model is not available to this key. Ask your administrator to choose another model.',
                in_array($response->status(), [429, 503], true) => 'The AI service is busy. Please try again in a moment.',
                default => 'The AI service could not process the request. Please try again.',
            });
        }
        $message = $response->json('choices.0.message');
        if (!is_array($message)) {
            throw new ChatUnavailable('The AI service returned an unexpected answer.');
        }
        $calls = [];
        foreach ($message['tool_calls'] ?? [] as $call) {
            $arguments = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);
            $entry = ['id' => (string) ($call['id'] ?? ''), 'name' => (string) ($call['function']['name'] ?? ''), 'arguments' => is_array($arguments) ? $arguments : []];
            if (isset($call['extra_content']) && is_array($call['extra_content'])) {
                $entry['extra_content'] = $call['extra_content']; // Gemini 3 needs its thought signature echoed back
            }
            $calls[] = $entry;
        }

        return ['content' => isset($message['content']) ? (string) $message['content'] : null, 'tool_calls' => $calls];
    }
}
