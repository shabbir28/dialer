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
    private const MAX_STEPS = 12;
    private const HISTORY = 40;

    public function __construct(private readonly ChatModel $model, private readonly ApiCatalog $catalog, private readonly InternalApi $api) {}

    public function run(Request $request, User $user, int $organization, int $conversation): void
    {
        $deadline = microtime(true) + 80;
        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            if (microtime(true) > $deadline) {
                $this->say($conversation, 'assistant', 'This took too long. Please send a shorter request and try again.');
                return;
            }
            $reply = $this->model->complete($this->history($user, $organization, $conversation), self::tools());
            $message = $this->say($conversation, 'assistant', $reply['content'], $reply['tool_calls'] === [] ? null : array_map(fn (array $c): array => [
                'id' => $c['id'], 'type' => 'function', 'function' => ['name' => $c['name'], 'arguments' => json_encode($c['arguments'] ?: new \stdClass(), JSON_THROW_ON_ERROR)],
            ] + (isset($c['extra_content']) ? ['extra_content' => $c['extra_content']] : []), $reply['tool_calls']));
            if ($reply['tool_calls'] === []) {
                return;
            }
            foreach ($reply['tool_calls'] as $call) {
                $this->say($conversation, 'tool', $this->tool($request, $user, $organization, $conversation, $message, $call), null, $call['id']);
            }
        }
        $this->say($conversation, 'assistant', 'I could not finish this in one go. Tell me what to do next.');
    }

    /** Executes a member-approved action and lets the model report back (and continue if it has more to do). */
    public function execute(Request $request, User $user, int $organization, string $actionId, ?string $password = null): void
    {
        $action = DB::table('chat_actions')->where('id', $actionId)->first();
        $body = json_decode((string) $action->body, true) ?: [];
        $secret = $password !== null && self::needsPassword($action->method, $action->path, (string) $action->body);
        if ($secret) {
            $body['password'] = $password; // typed by the member on the card; never stored, logged or shown to the model
        }
        $result = $this->api->call($request, $user, $organization, $action->method, $action->path, $body, $secret);
        if (isset($body['password'])) {
            // Keep no copy of a password once the request has run.
            $kept = json_decode((string) $action->body, true) ?: [];
            unset($kept['password']);
            DB::table('chat_actions')->where('id', $actionId)->update(['body' => json_encode($kept ?: new \stdClass(), JSON_THROW_ON_ERROR)]);
        }
        $ok = $result['status'] >= 200 && $result['status'] < 300;
        $note = $ok ? 'Done' : (string) ($result['body']['error']['message'] ?? $result['body']['message'] ?? $result['body']['error'] ?? 'The request was refused.');
        $details = $result['body']['error']['details'] ?? null;
        if (!$ok && is_array($details) && $details !== []) {
            // Say which field was wrong, for example "email: The email field must be a valid email address."
            $note .= ' ('.collect($details)->map(fn ($messages, $field) => (is_string($field) ? $field.': ' : '').implode(' ', array_map('strval', (array) $messages)))->implode('; ').')';
        }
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
                    'body' => ['type' => 'object', 'description' => 'The full JSON request body with every field the endpoint needs. Use {} only for DELETE.'],
                    'summary' => ['type' => 'string', 'description' => 'One plain sentence saying what will change, for the member to approve']],
                ['method', 'path', 'body', 'summary']),
        ];
    }

    /** Creating a user needs a password. The member types it on the Confirm card so it never passes through the model. */
    public static function needsPassword(string $method, string $path, ?string $body = null): bool
    {
        return strtoupper($method) === 'POST' && $path === '/api/v1/identity/users' && !is_string((json_decode((string) $body, true) ?: [])['password'] ?? null);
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
                $body = $arguments['body'] ?? [];
                if (is_string($body)) {
                    $body = json_decode($body, true); // some models send the body as a JSON string
                }
                $body = is_array($body) ? $body : [];
                $denied = $this->api->denied($method, $path, $organization, $body);
                if ($denied !== null || $method === 'GET') {
                    return 'Refused: '.($denied ?? 'use get_api for reads.');
                }
                if ($body === [] && in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
                    return 'Not staged: the body is empty. Call change_api again with the full body (every required field from find_api), do not ask the member to confirm an empty request.';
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
        $asked = $rows->last(fn ($row) => $row->role === 'user');
        $messages = [['role' => 'system', 'content' => $this->prompt($user, $organization, $asked === null ? [] : $this->catalog->search((string) $asked->content, $organization, 6))]];
        foreach ($rows as $row) {
            $entry = ['role' => $row->role, 'content' => $row->content ?? ''];
            if ($row->role === 'system') {
                // Some providers (Gemini) refuse a turn that ends on a system message, so notes about confirmed actions go in as the member's turn.
                $entry = ['role' => 'user', 'content' => '[App note] '.$row->content];
            }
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

    /** @param list<array<string, mixed>> $likely Endpoints that match the member's latest request, so the model can skip a search step. */
    private function prompt(User $user, int $organization, array $likely = []): string
    {
        $hint = $likely === [] ? '' : "\n- Endpoints that probably fit the member's latest request (already checked, use them directly and call find_api only if none fits): ".json_encode($likely, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return <<<TEXT
You are the Dialvora Assistant inside a contact-center management app (a VICIdial/Asterisk environment). You help the signed-in member do their work: answer questions about their data and make changes through the app's API.
Today is {$this->today()}. The current workspace id is {$organization}. The member's role is {$this->role($user)}. You act only with the member's own permissions; if something is refused, say so plainly.

How to work:
- Reply in the language of the member's latest message. English message: answer in English. Roman Urdu (Urdu in Latin letters): answer in Roman Urdu. Urdu script: answer in Urdu script. Never use Hindi/Devanagari script. Never switch language on your own. Keep answers short and clear.
- Find the right endpoint with find_api, read data with get_api, and make any change with change_api. Changes never run until the member presses Confirm, so describe each change in one plain sentence.
- Never invent ids. Look them up first (for example list campaigns before editing one). Check whether the thing already exists before creating it.
- If a required detail is missing (name, code, number), ask one short question. For optional settings use sensible defaults and say which you used.
- Do several steps in a row when needed (for example create a campaign, then add a group) but stage them one change at a time when a later step depends on an earlier result.
- Never ask for or repeat passwords, tokens or secrets in your answers. When creating a user: if the member gave a password in the chat, put it in the request body exactly as given; if they did not, stage the request WITHOUT a password and the Confirm card will ask them for it. Never invent a password. Other secrets (tokens, API keys) are never set from chat.
- Be efficient: use the exact path from find_api, do not guess paths, and do not repeat a failing call. If something fails twice, stop and tell the member what is wrong in plain words. Use workspace paths (/api/v1/organizations/{id}/...) when both kinds exist.
- Phone numbers and emails you read are shortened for privacy. Never guess the hidden digits.
- This app must not place live calls from chat. For anything about calling, explain how to do it from the Softphone page instead.

App facts (follow these exactly, they are the real rules):
- User roles are codes: "super_admin" = Super Admin (platform-wide), "admin" = Admin, "agent" = Agent, "team_lead" = Team Lead (reads the dashboard, live monitoring, users and call history of their campaigns), "custom:<id>" = a custom Softphone role. When the member says "admin" use "admin"; "super admin" use "super_admin".
- Create a user: POST /api/v1/identity/users with name, email, password, role. Add "organization_id": {$organization} for admin, agent, team_lead and custom roles; a Team Lead also needs campaigns assigned. NEVER send organization_id for super_admin. Send the email exactly as the member gave it. If the server rejects the email, tell the member the rule from the error message instead of changing the address.
- Give a user campaigns: first find the campaign id with GET /api/v1/organizations/{$organization}/campaigns (match by name or code), then PUT /api/v1/organizations/{$organization}/campaign-assignments/<user id> with {"campaign_ids": [ids]}. This replaces the user's whole list, so include campaigns they already have (GET /api/v1/organizations/{$organization}/campaign-assignments shows them). Super Admins already see every campaign, so skip this for them.
- For "create a user and assign a campaign": stage the user first. After the member confirms you get the new user id; then stage the campaign assignment right away without asking again.
- Create a campaign: POST /api/v1/organizations/{$organization}/campaigns with code (UPPERCASE letters, digits, _ or -), name and kind ("outreach" for sales/outbound, "service" for support). Use the name in upper case as the code when none is given.
- Edit a campaign (dial level, dial mode, status...): PATCH /api/v1/organizations/{$organization}/campaigns/<id> with {"options": {...}, "expected_revision": <the campaign's current revision number from the GET list>}. expected_revision is required. Options are REPLACED as a whole, so first GET the campaign list, copy that campaign's current options and change only what was asked. Useful option keys: dial_mode (Manual|Preview|Ratio|Blended|Inbound|Press-1), dial_level (0-100), requested_status (Draft|Active|Paused|Completed|Archived), hopper_target, manual_ring (seconds). "Pause/stop a campaign" = requested_status Paused; "start" = Active. Delete = DELETE (archives it).
- Users: list with GET /api/v1/identity/users; rename or change role with PATCH /api/v1/identity/users/<id> {"name"} or {"role"}; deactivate with DELETE /api/v1/identity/users/<id>.
- User groups (teams): GET/POST /api/v1/organizations/{$organization}/teams (POST needs name and branch_id; get branch ids from GET .../branches). Put an Agent in a group with PATCH .../memberships/<user id>/agent-group {"team_id": id or null}.
- Lead lists: GET/POST /api/v1/organizations/{$organization}/lead-lists (POST {"name"}); a list's leads: GET .../lead-lists/<id>/records. Lead counts and searches: GET .../lead-search.
- Do Not Call (DNC) list: GET .../compliance/suppressions.
- Numbers and summaries: today's live picture (calls, agents, campaigns) is GET .../monitoring/realtime; totals are GET .../overview; call history is GET .../calls; saved dispositions are GET .../disposition-activity. For numbers, always use these GET endpoints and summarise the answer in a few lines (counts, top items), not raw JSON.
- When a confirmed change fails, read the field error, fix that field and stage it again once. Do not change details the member gave you (email, name, role) to make it pass; ask instead.{$hint}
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
