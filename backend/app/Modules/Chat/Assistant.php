<?php

declare(strict_types=1);

namespace App\Modules\Chat;

use App\Modules\Identity\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Runs the model's tool loop for one conversation. Reads run at once; every change waits for the member's confirmation. */
final class Assistant
{
    private const MAX_STEPS = 6;
    private const HISTORY = 40;

    public function __construct(private readonly ChatModel $model, private readonly ApiCatalog $catalog, private readonly InternalApi $api) {}

    public function run(Request $request, User $user, int $organization, int $conversation): void
    {
        $deadline = microtime(true) + 50;
        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            if (microtime(true) > $deadline) {
                $this->say($conversation, 'assistant', 'Is mein zyada waqt lag gaya. Kripya apna sawal chhota karke dobara bhejein.');
                return;
            }
            $reply = $this->model->complete($this->history($user, $organization, $conversation), self::tools());
            $message = $this->say($conversation, 'assistant', $reply['content'], $reply['tool_calls'] === [] ? null : array_map(fn (array $c): array => [
                'id' => $c['id'], 'type' => 'function', 'function' => ['name' => $c['name'], 'arguments' => json_encode($c['arguments'] ?: new \stdClass(), JSON_THROW_ON_ERROR)],
            ], $reply['tool_calls']));
            if ($reply['tool_calls'] === []) {
                return;
            }
            foreach ($reply['tool_calls'] as $call) {
                $this->say($conversation, 'tool', $this->tool($request, $user, $organization, $conversation, $message, $call), null, $call['id']);
            }
        }
        $this->say($conversation, 'assistant', 'Main is kaam ko ek hi baar mein poora nahi kar saka. Kripya batayein ke agla qadam kya ho.');
    }

    /** Executes a member-approved action and lets the model report back (and continue if it has more to do). */
    public function execute(Request $request, User $user, int $organization, string $actionId): void
    {
        $action = DB::table('chat_actions')->where('id', $actionId)->first();
        $result = $this->api->call($request, $user, $organization, $action->method, $action->path, json_decode((string) $action->body, true) ?: []);
        $ok = $result['status'] >= 200 && $result['status'] < 300;
        $note = $ok ? 'Done' : (string) ($result['body']['error']['message'] ?? $result['body']['message'] ?? $result['body']['error'] ?? 'The request was refused.');
        DB::table('chat_actions')->where('id', $actionId)->update([
            'status' => $ok ? 'done' : 'failed', 'result_status' => $result['status'], 'result_note' => Str::limit($note, 380, '…'), 'resolved_at' => now(),
        ]);
        $this->say((int) $action->conversation_id, 'system', 'The member confirmed this action and it was executed: '.$action->method.' '.$action->path
            .' -> HTTP '.$result['status'].' '.InternalApi::forModel($result['body']));
        $this->run($request, $user, $organization, (int) $action->conversation_id);
    }

    /** @return list<array<string, mixed>> */
    public static function tools(): array
    {
        $function = fn (string $name, string $description, array $properties, array $required): array => ['type' => 'function', 'function' => [
            'name' => $name, 'description' => $description,
            'parameters' => ['type' => 'object', 'properties' => $properties ?: new \stdClass(), 'required' => $required],
        ]];

        return [
            $function('find_api', 'Search the application API for endpoints. Use plain keywords such as "campaign create" or "lead list". Returns method, path, query and body shape.',
                ['query' => ['type' => 'string']], ['query']),
            $function('get_api', 'Read data with a GET request to an /api/v1 path found with find_api. Runs immediately.',
                ['path' => ['type' => 'string'], 'query' => ['type' => 'object', 'description' => 'Query string parameters such as per_page or page']], ['path']),
            $function('change_api', 'Create, update or delete something (POST, PUT, PATCH, DELETE). It does NOT run: the member sees a Confirm button first.',
                ['method' => ['type' => 'string', 'enum' => ['POST', 'PUT', 'PATCH', 'DELETE']], 'path' => ['type' => 'string'],
                    'body' => ['type' => 'object'], 'summary' => ['type' => 'string', 'description' => 'One plain sentence saying what will change, for the member to approve']],
                ['method', 'path', 'summary']),
        ];
    }

    /** @param array{id: string, name: string, arguments: array<string, mixed>} $call */
    private function tool(Request $request, User $user, int $organization, int $conversation, int $message, array $call): string
    {
        $arguments = $call['arguments'];
        switch ($call['name']) {
            case 'find_api':
                return InternalApi::forModel($this->catalog->search((string) ($arguments['query'] ?? ''), $organization) ?: 'No matching endpoint. Try different keywords.');
            case 'get_api':
                $query = is_array($arguments['query'] ?? null) ? $arguments['query'] : [];
                $result = $this->api->call($request, $user, $organization, 'GET', (string) ($arguments['path'] ?? ''), $query);

                return InternalApi::forModel($result);
            case 'change_api':
                $method = strtoupper((string) ($arguments['method'] ?? ''));
                $path = (string) ($arguments['path'] ?? '');
                $body = is_array($arguments['body'] ?? null) ? $arguments['body'] : [];
                $denied = $this->api->denied($method, $path, $organization, $body);
                if ($denied !== null || $method === 'GET') {
                    return 'Refused: '.($denied ?? 'use get_api for reads.');
                }
                $id = (string) Str::uuid();
                DB::table('chat_actions')->insert(['id' => $id, 'conversation_id' => $conversation, 'message_id' => $message, 'method' => $method, 'path' => $path,
                    'body' => json_encode($body ?: new \stdClass(), JSON_THROW_ON_ERROR), 'summary' => Str::limit((string) ($arguments['summary'] ?? $method.' '.$path), 290, '…'), 'created_at' => now()]);

                return 'Staged (not executed). The member must press Confirm first. Do not say it is done; ask them to confirm.';
            default:
                return 'Unknown tool.';
        }
    }

    /** @return list<array<string, mixed>> */
    private function history(User $user, int $organization, int $conversation): array
    {
        $rows = DB::table('chat_messages')->where('conversation_id', $conversation)->orderByDesc('id')->limit(self::HISTORY)->get()->reverse()->values();
        // A cut history must not start with an orphaned tool answer.
        while ($rows->isNotEmpty() && $rows->first()->role === 'tool') {
            $rows->shift();
        }
        $messages = [['role' => 'system', 'content' => $this->prompt($user, $organization)]];
        foreach ($rows as $row) {
            $entry = ['role' => $row->role, 'content' => $row->content ?? ''];
            if ($row->tool_calls !== null) {
                $entry['tool_calls'] = json_decode($row->tool_calls, true);
                if (($row->content ?? '') === '') {
                    $entry['content'] = null;
                }
            }
            if ($row->tool_call_id !== null) {
                $entry['tool_call_id'] = $row->tool_call_id;
            }
            $messages[] = $entry;
        }

        return $messages;
    }

    private function prompt(User $user, int $organization): string
    {
        return <<<TEXT
You are the Dialvora Assistant inside a contact-center management app (a VICIdial/Asterisk environment). You help the signed-in member do their work: answer questions about their data and make changes through the app's API.
Today is {$this->today()}. The current workspace id is {$organization}. The member's role is {$this->role($user)}. You act only with the member's own permissions; if something is refused, say so plainly.

How to work:
- Reply in the member's language. If they write Roman Urdu, answer in Roman Urdu (never Hindi script); if English, answer in English. Keep answers short and clear.
- Find the right endpoint with find_api, read data with get_api, and make any change with change_api. Changes never run until the member presses Confirm, so describe each change in one plain sentence.
- Never invent ids. Look them up first (for example list campaigns before editing one). Check whether the thing already exists before creating it.
- If a required detail is missing (name, code, number), ask one short question. For optional settings use sensible defaults and say which you used.
- Do several steps in a row when needed (for example create a campaign, then add a group) but stage them one change at a time when a later step depends on an earlier result.
- Never ask for, show or set passwords, tokens or secrets. Tell the member to use the Users page for passwords.
- Phone numbers and emails you read are shortened for privacy. Never guess the hidden digits.
- This app must not place live calls from chat. For anything about calling, explain how to do it from the Softphone page instead.
TEXT;
    }

    private function today(): string
    {
        return now()->toDateString();
    }

    private function role(User $user): string
    {
        return $user->isSuperAdmin() ? 'Super Admin' : ($user->platform_role === 'operator' ? 'Admin' : (string) $user->platform_role);
    }

    private function say(int $conversation, string $role, ?string $content, ?array $toolCalls = null, ?string $toolCallId = null): int
    {
        DB::table('chat_conversations')->where('id', $conversation)->update(['updated_at' => now()]);

        return (int) DB::table('chat_messages')->insertGetId(['conversation_id' => $conversation, 'role' => $role, 'content' => $content,
            'tool_calls' => $toolCalls === null ? null : json_encode($toolCalls, JSON_THROW_ON_ERROR), 'tool_call_id' => $toolCallId, 'created_at' => now()]);
    }

    /** Adds a plain message from outside the loop (the member's text). */
    public function remember(int $conversation, string $role, string $content): int
    {
        return $this->say($conversation, $role, $content);
    }
}
