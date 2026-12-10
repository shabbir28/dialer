<?php

declare(strict_types=1);

namespace App\Modules\Chat;

/** The language model behind the assistant. Only the reply shape matters to the rest of the module. */
interface ChatModel
{
    public function configured(): bool;

    /**
     * @param list<array<string, mixed>> $messages OpenAI-style chat messages
     * @param list<array<string, mixed>> $tools OpenAI-style function tools
     * @return array{content: ?string, tool_calls: list<array{id: string, name: string, arguments: array<string, mixed>}>}
     * @throws ChatUnavailable
     */
    public function complete(array $messages, array $tools): array;
}
