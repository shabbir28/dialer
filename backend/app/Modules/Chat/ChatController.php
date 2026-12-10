<?php

declare(strict_types=1);

namespace App\Modules\Chat;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The member's own assistant conversations. Every read and change runs through the normal API as that member. */
final class ChatController
{
    public function __construct(private readonly Assistant $assistant, private readonly ChatModel $model) {}

    public function index(ChatRequest $request, int $organization): JsonResponse
    {
        $user = $this->member($request, $organization);
        $rows = DB::table('chat_conversations')->where('organization_id', $organization)->where('user_id', $user->getKey())
            ->orderByDesc('updated_at')->limit(30)->get(['id', 'title', 'updated_at']);

        return ApiResponse::success($request, [
            'configured' => $this->model->configured(),
            'conversations' => $rows->map(fn ($c): array => ['id' => (int) $c->id, 'title' => $c->title, 'updated_at' => $this->iso($c->updated_at)])->all(),
        ]);
    }

    public function store(ChatRequest $request, int $organization): JsonResponse
    {
        $user = $this->member($request, $organization);
        $id = DB::table('chat_conversations')->insertGetId(['organization_id' => $organization, 'user_id' => $user->getKey(),
            'title' => $request->validated('title', 'New chat'), 'created_at' => now(), 'updated_at' => now()]);

        return ApiResponse::success($request, ['id' => (int) $id, 'title' => $request->validated('title', 'New chat'), 'items' => []], 201);
    }

    public function show(ChatRequest $request, int $organization, int $conversation): JsonResponse
    {
        $this->member($request, $organization);
        $row = $this->owned($request, $organization, $conversation);

        return ApiResponse::success($request, $this->view($row));
    }

    public function destroy(ChatRequest $request, int $organization, int $conversation): JsonResponse
    {
        $this->member($request, $organization);
        $this->owned($request, $organization, $conversation);
        DB::table('chat_conversations')->where('id', $conversation)->delete();

        return ApiResponse::success($request, ['deleted' => true]);
    }

    public function send(ChatRequest $request, int $organization, int $conversation): JsonResponse
    {
        $user = $this->member($request, $organization);
        $row = $this->owned($request, $organization, $conversation);
        $recent = DB::table('chat_messages as m')->join('chat_conversations as c', 'c.id', '=', 'm.conversation_id')->where('c.user_id', $user->getKey())
            ->where('m.role', 'user')->where('m.created_at', '>', now()->subMinute())->count();
        if ($recent >= 20) {
            return ApiResponse::error($request, 429, 'rate_limited', 'Too many messages. Please wait a minute.');
        }
        $text = $request->validated('content');
        $this->assistant->remember($conversation, 'user', $text);
        if ($row->title === 'New chat') {
            DB::table('chat_conversations')->where('id', $conversation)->update(['title' => Str::limit($text, 60, '…')]);
        }
        $notice = null;
        try {
            $this->assistant->run($request, $user, $organization, $conversation);
        } catch (ChatUnavailable $failure) {
            $notice = $failure->getMessage();
        }

        return ApiResponse::success($request, $this->view($this->owned($request, $organization, $conversation)) + ['notice' => $notice]);
    }

    public function confirm(ChatRequest $request, int $organization, string $action): JsonResponse
    {
        $user = $this->member($request, $organization);
        $pending = DB::table('chat_actions')->where('id', $action)->first();
        if ($pending !== null && Assistant::needsPassword($pending->method, $pending->path, (string) $pending->body) && !is_string($request->validated('password'))) {
            return ApiResponse::error($request, 422, 'password_required', 'Type the new user\'s password in the box on the card (8 characters or more).');
        }
        $row = $this->claim($request, $organization, $action);
        $notice = null;
        try {
            $this->assistant->execute($request, $user, $organization, $action, $request->validated('password'));
        } catch (ChatUnavailable $failure) {
            $notice = $failure->getMessage();
        }

        return ApiResponse::success($request, $this->view($this->owned($request, $organization, (int) $row->conversation_id)) + ['notice' => $notice]);
    }

    public function cancel(ChatRequest $request, int $organization, string $action): JsonResponse
    {
        $this->member($request, $organization);
        $row = $this->claim($request, $organization, $action, 'cancelled');
        DB::table('chat_messages')->insert(['conversation_id' => $row->conversation_id, 'role' => 'system', 'created_at' => now(),
            'content' => 'The member cancelled this action, it was not executed: '.$row->method.' '.$row->path]);

        return ApiResponse::success($request, $this->view($this->owned($request, $organization, (int) $row->conversation_id)) + ['notice' => null]);
    }

    private function member(ChatRequest $request, int $organization): \App\Modules\Identity\User
    {
        $user = $request->user();
        DirectoryAccess::scope($user, $organization);
        abort_unless(!$user->isAgent() && !$user->isCustomRole() && !$user->isTeamLead() && $user->hasPermission('campaigns.read', $organization), 403);

        return $user;
    }

    private function owned(ChatRequest $request, int $organization, int $conversation): object
    {
        $row = DB::table('chat_conversations')->where('id', $conversation)->where('organization_id', $organization)
            ->where('user_id', $request->user()->getKey())->first();
        abort_if($row === null, 404);

        return $row;
    }

    /** Marks a pending action as decided exactly once, so a double click cannot run it twice. */
    private function claim(ChatRequest $request, int $organization, string $action, string $status = 'running'): object
    {
        abort_unless(Str::isUuid($action), 404);

        return DB::transaction(function () use ($request, $organization, $action, $status): object {
            $row = DB::table('chat_actions as a')->join('chat_conversations as c', 'c.id', '=', 'a.conversation_id')
                ->where('a.id', $action)->where('c.organization_id', $organization)->where('c.user_id', $request->user()->getKey())
                ->lockForUpdate()->first(['a.*']);
            abort_if($row === null, 404);
            abort_unless($row->status === 'pending', 409, 'This action was already decided.');
            DB::table('chat_actions')->where('id', $action)->update(['status' => $status, 'resolved_at' => now()]);

            return $row;
        });
    }

    /** @return array<string, mixed> */
    private function view(object $conversation): array
    {
        $messages = DB::table('chat_messages')->where('conversation_id', $conversation->id)->orderBy('id')->get();
        $actions = DB::table('chat_actions')->where('conversation_id', $conversation->id)->orderBy('created_at')->get()->groupBy('message_id');
        $items = [];
        $held = [];
        // A staged change is shown after the assistant's explanation of it, not before.
        foreach ($messages as $message) {
            foreach ($actions->get($message->id, collect()) as $action) {
                $held[] = ['type' => 'action', 'id' => $action->id, 'summary' => $action->summary, 'method' => $action->method, 'path' => $action->path, 'needs_password' => Assistant::needsPassword($action->method, $action->path, (string) $action->body),
                    'status' => $action->status, 'note' => $action->result_note, 'at' => $this->iso($action->created_at)];
            }
            if (in_array($message->role, ['user', 'assistant'], true) && trim((string) $message->content) !== '') {
                $items[] = ['type' => 'message', 'id' => (int) $message->id, 'role' => $message->role, 'content' => $message->content, 'at' => $this->iso($message->created_at)];
                if ($message->role === 'assistant') {
                    array_push($items, ...$held);
                    $held = [];
                }
            }
        }
        array_push($items, ...$held);

        return ['id' => (int) $conversation->id, 'title' => $conversation->title, 'items' => $items];
    }

    private function iso(mixed $value): string
    {
        return \Illuminate\Support\Carbon::parse($value)->utc()->toISOString();
    }
}
