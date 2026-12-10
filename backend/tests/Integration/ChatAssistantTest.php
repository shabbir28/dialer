<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Chat\ChatModel;
use App\Modules\Chat\ChatUnavailable;
use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ChatAssistantTest extends WorkspaceTestCase
{
    /** @var list<array<string, mixed>> */
    private array $seen = [];

    /** @param list<callable(list<array<string, mixed>>): array<string, mixed>> $script */
    private function model(array $script, bool $configured = true): void
    {
        $this->seen = [];
        $test = $this;
        $this->app->instance(ChatModel::class, new class($script, $configured, $test) implements ChatModel {
            public function __construct(private array $script, private bool $configured, private ChatAssistantTest $test) {}
            public function configured(): bool { return $this->configured; }
            public function complete(array $messages, array $tools): array
            {
                $this->test->record($messages, $tools);
                $next = array_shift($this->script);
                if ($next === null) {
                    throw new ChatUnavailable('The AI service did not answer in time. Please try again.');
                }
                return $next($messages);
            }
        });
    }

    public function record(array $messages, array $tools): void
    {
        $this->seen[] = ['messages' => $messages, 'tools' => $tools];
    }

    private static function toolCall(string $name, array $arguments): array
    {
        return ['content' => null, 'tool_calls' => [['id' => 'call_'.Str::random(8), 'name' => $name, 'arguments' => $arguments]]];
    }

    private static function say(string $text): array
    {
        return ['content' => $text, 'tool_calls' => []];
    }

    public function test_the_assistant_finds_reads_stages_and_only_changes_after_confirmation(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id.'/chat';
        $campaigns = '/api/v1/organizations/'.$org->id.'/campaigns';
        $this->model([]);
        $this->getJson($base.'/conversations')->assertOk()->assertJsonPath('data.configured', true);
        $id = $this->postJson($base.'/conversations', [])->assertCreated()->json('data.id');

        $this->model([
            fn () => self::toolCall('find_api', ['query' => 'campaign create']),
            fn () => self::toolCall('get_api', ['path' => $campaigns, 'query' => ['per_page' => 5]]),
            fn () => self::toolCall('change_api', ['method' => 'POST', 'path' => $campaigns, 'summary' => 'Create the FE campaign',
                'body' => ['code' => 'FE', 'name' => 'FE', 'kind' => 'outreach', 'options' => ['dial_mode' => 'Manual', 'requested_status' => 'Active']]]),
            fn () => self::say('Main FE campaign bana dunga. Kripya Confirm karein.'),
        ]);
        $sent = $this->postJson($base.'/conversations/'.$id.'/messages', ['content' => 'FE ki campaign bana do'])->assertOk()->assertJsonPath('data.notice', null)->json('data');
        $this->assertSame(0, DB::table('campaigns')->where('organization_id', $org->id)->count(), 'nothing changes before confirmation');
        $types = array_column($sent['items'], 'type');
        $this->assertSame(['message', 'message', 'action'], $types);
        $action = $sent['items'][2];
        $this->assertSame('pending', $action['status']);
        $this->assertSame('Create the FE campaign', $action['summary']);
        $this->assertSame('FE ki campaign bana do', $sent['items'][0]['content']);
        // The model saw a real endpoint and the member's own empty list, with the tools offered.
        $toolText = implode(' ', array_column(array_filter($this->seen[1]['messages'], fn ($m) => ($m['role'] ?? '') === 'tool'), 'content'));
        $this->assertStringContainsString('/campaigns', $toolText);
        $this->assertSame(['find_api', 'get_api', 'change_api'], array_map(fn ($t) => $t['function']['name'], $this->seen[0]['tools']));
        $this->assertStringContainsString('Roman Urdu', $this->seen[0]['messages'][0]['content']);

        $this->model([fn () => self::say('FE campaign ban gayi.')]);
        $done = $this->postJson($base.'/actions/'.$action['id'].'/confirm')->assertOk()->json('data');
        $this->assertSame(1, DB::table('campaigns')->where('organization_id', $org->id)->where('code', 'FE')->count());
        $this->assertSame('done', $done['items'][2]['status']);
        $this->assertSame('FE campaign ban gayi.', array_values(array_filter($done['items'], fn ($i) => $i['type'] === 'message'))[2]['content']);
        $systemNote = array_values(array_filter($this->seen[0]['messages'], fn ($m) => ($m['role'] ?? '') === 'system'));
        $this->assertStringContainsString('HTTP 201', end($systemNote)['content']);
        $this->postJson($base.'/actions/'.$action['id'].'/confirm')->assertConflict();
        $this->postJson($base.'/actions/'.$action['id'].'/cancel')->assertConflict();
    }

    public function test_a_cancelled_action_never_runs_and_a_refused_path_is_never_staged(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id.'/chat';
        $id = $this->postJson($base.'/conversations', [])->assertCreated()->json('data.id');
        $this->model([
            fn () => self::toolCall('change_api', ['method' => 'POST', 'path' => '/api/v1/auth/login', 'summary' => 'x', 'body' => []]),
            fn () => self::toolCall('change_api', ['method' => 'POST', 'path' => '/api/v1/organizations/'.($org->id + 1).'/campaigns', 'summary' => 'other workspace', 'body' => []]),
            fn () => self::toolCall('change_api', ['method' => 'POST', 'path' => '/api/v1/identity/users', 'summary' => 'user', 'body' => ['name' => 'A', 'password' => 'longenough1']]),
            fn () => self::toolCall('change_api', ['method' => 'POST', 'path' => '/api/v1/organizations/'.$org->id.'/campaigns', 'summary' => 'Create FE',
                'body' => ['code' => 'FE', 'name' => 'FE', 'kind' => 'outreach']]),
            fn () => self::say('Confirm?'),
        ]);
        $sent = $this->postJson($base.'/conversations/'.$id.'/messages', ['content' => 'kuch karo'])->assertOk()->json('data');
        $this->assertSame(1, DB::table('chat_actions')->where('conversation_id', $id)->count(), 'only the allowed change was staged');
        $refusals = array_values(array_filter($this->seen[3]['messages'], fn ($m) => ($m['role'] ?? '') === 'tool'));
        $this->assertCount(3, $refusals);
        foreach ($refusals as $refusal) {
            $this->assertStringStartsWith('Refused:', $refusal['content']);
        }
        $action = array_values(array_filter($sent['items'], fn ($i) => $i['type'] === 'action'))[0];
        $cancelled = $this->postJson($base.'/actions/'.$action['id'].'/cancel')->assertOk()->json('data');
        $this->assertSame('cancelled', array_values(array_filter($cancelled['items'], fn ($i) => $i['type'] === 'action'))[0]['status']);
        $this->assertSame(0, DB::table('campaigns')->where('organization_id', $org->id)->count());
    }

    public function test_the_assistant_acts_with_the_members_own_permissions_and_conversations_are_private(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id.'/chat';
        $id = $this->postJson($base.'/conversations', [])->assertCreated()->json('data.id');

        // An auditor may read but not change: the confirmed change is refused by the normal policy.
        $auditor = User::create(['email' => Str::uuid().'@example.test', 'name' => 'Auditor', 'password' => Str::random(36), 'platform_role' => 'auditor'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $auditor->id, 'role' => 'viewer']);
        $this->asMember($auditor);
        $this->getJson($base.'/conversations/'.$id)->assertNotFound();
        $mine = $this->postJson($base.'/conversations', [])->assertCreated()->json('data.id');
        $this->model([
            fn () => self::toolCall('change_api', ['method' => 'POST', 'path' => '/api/v1/organizations/'.$org->id.'/campaigns', 'summary' => 'Create FE',
                'body' => ['code' => 'FE', 'name' => 'FE', 'kind' => 'outreach']]),
            fn () => self::say('Confirm?'),
        ]);
        $sent = $this->postJson($base.'/conversations/'.$mine.'/messages', ['content' => 'FE banao'])->assertOk()->json('data');
        $action = array_values(array_filter($sent['items'], fn ($i) => $i['type'] === 'action'))[0];
        $this->model([fn () => self::say('Mujhe ijazat nahi mili.')]);
        $result = $this->postJson($base.'/actions/'.$action['id'].'/confirm')->assertOk()->json('data');
        $this->assertSame('failed', array_values(array_filter($result['items'], fn ($i) => $i['type'] === 'action'))[0]['status']);
        $this->assertSame(0, DB::table('campaigns')->where('organization_id', $org->id)->count());
        $this->asMember($super);
        $this->postJson($base.'/actions/'.$action['id'].'/confirm')->assertNotFound();

        // Agents and custom-role members have no assistant.
        $agent = User::create(['email' => Str::uuid().'@example.test', 'name' => 'Agent', 'password' => Str::random(36), 'platform_role' => 'agent'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $agent->id, 'role' => 'viewer']);
        $this->asMember($agent);
        $this->getJson($base.'/conversations')->assertForbidden();
    }

    public function test_setup_and_model_failures_are_reported_without_provider_details(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id.'/chat';
        $id = $this->postJson($base.'/conversations', [])->assertCreated()->json('data.id');
        $this->model([], false);
        $this->getJson($base.'/conversations')->assertOk()->assertJsonPath('data.configured', false);
        $reply = $this->postJson($base.'/conversations/'.$id.'/messages', ['content' => 'hello'])->assertOk()->json('data');
        $this->assertSame('The AI service did not answer in time. Please try again.', $reply['notice']);
        $this->assertSame('hello', $reply['items'][0]['content']);
        $this->postJson($base.'/conversations/'.$id.'/messages', ['content' => ''])->assertUnprocessable();
        $this->postJson($base.'/conversations/'.$id.'/messages', ['content' => str_repeat('a', 2001)])->assertUnprocessable();
        $this->postJson($base.'/conversations/'.$id.'/messages', ['content' => 'x', 'extra' => 1])->assertUnprocessable();
        $this->deleteJson($base.'/conversations/'.$id)->assertOk();
        $this->getJson($base.'/conversations/'.$id)->assertNotFound();
    }
}
