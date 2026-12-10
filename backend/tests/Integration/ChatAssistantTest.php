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
        $systemNote = array_values(array_filter($this->seen[0]['messages'], fn ($m) => str_starts_with((string) ($m['content'] ?? ''), '[App note]')));
        $this->assertStringContainsString('HTTP 201', end($systemNote)['content']);
        $this->postJson($base.'/actions/'.$action['id'].'/confirm')->assertConflict();
        $this->postJson($base.'/actions/'.$action['id'].'/cancel')->assertConflict();
    }

    public function test_a_new_users_password_is_typed_on_the_card_and_never_reaches_the_model(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id.'/chat';
        $users = '/api/v1/identity/users';
        $this->model([]);
        $id = $this->postJson($base.'/conversations', [])->assertCreated()->json('data.id');
        $body = ['organization_id' => $org->id, 'name' => 'Umer', 'email' => 'umer.chat@goconnectivo.com', 'role' => 'agent'];

        $this->model([
            fn () => self::toolCall('change_api', ['method' => 'POST', 'path' => $users, 'summary' => 'Create Umer', 'body' => $body]),
            fn () => self::say('Confirm karein, password card par likhein.'),
        ]);
        $sent = $this->postJson($base.'/conversations/'.$id.'/messages', ['content' => 'umer ko agent bana do'])->assertOk()->json('data');
        $card = array_values(array_filter($sent['items'], fn ($i) => $i['type'] === 'action'));
        $this->assertCount(1, $card);
        $this->assertTrue($card[0]['needs_password']);

        $this->postJson($base.'/actions/'.$card[0]['id'].'/confirm', [])->assertStatus(422)->assertJsonPath('error.code', 'password_required');
        $this->postJson($base.'/actions/'.$card[0]['id'].'/confirm', ['password' => 'short'])->assertStatus(422);
        $this->assertSame(0, DB::table('users')->where('email', 'umer.chat@goconnectivo.com')->count());
        $this->assertSame('pending', DB::table('chat_actions')->where('id', $card[0]['id'])->value('status'));

        $this->model([fn () => self::say('User ban gaya.')]);
        $this->postJson($base.'/actions/'.$card[0]['id'].'/confirm', ['password' => 'Typed-On-Card-9'])->assertOk();
        $this->assertSame(1, DB::table('users')->where('email', 'umer.chat@goconnectivo.com')->count());
        $everything = json_encode([DB::table('chat_messages')->get(), DB::table('chat_actions')->get(), $this->seen]);
        $this->assertStringNotContainsString('Typed-On-Card-9', $everything);
        $this->assertStringNotContainsString('password', (string) DB::table('chat_actions')->where('id', $card[0]['id'])->value('body'), 'the staged action never holds a password');
    }

    public function test_a_password_the_member_gave_in_chat_is_used_and_no_copy_is_kept(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id.'/chat';
        $this->model([]);
        $id = $this->postJson($base.'/conversations', [])->assertCreated()->json('data.id');
        $this->model([
            fn () => self::toolCall('change_api', ['method' => 'POST', 'path' => '/api/v1/identity/users', 'summary' => 'Create Sara',
                'body' => ['organization_id' => $org->id, 'name' => 'Sara', 'email' => 'sara.chat@goconnectivo.com', 'role' => 'agent', 'password' => 'Given-In-Chat-7']]),
            fn () => self::toolCall('change_api', ['method' => 'PUT', 'path' => '/api/v1/organizations/'.$org->id.'/provider/keys', 'summary' => 'x', 'body' => ['api_key' => 'abc']]),
            fn () => self::say('Confirm karein.'),
        ]);
        $sent = $this->postJson($base.'/conversations/'.$id.'/messages', ['content' => 'sara ko agent bana do, password Given-In-Chat-7'])->assertOk()->json('data');
        $card = array_values(array_filter($sent['items'], fn ($i) => $i['type'] === 'action'));
        $this->assertCount(1, $card, 'only the user request was staged; other secrets stay refused');
        $this->assertFalse($card[0]['needs_password'], 'the card does not ask again when the member already gave one');
        $this->model([fn () => self::say('Ho gaya.')]);
        $this->postJson($base.'/actions/'.$card[0]['id'].'/confirm', [])->assertOk();
        $this->assertSame(1, DB::table('users')->where('email', 'sara.chat@goconnectivo.com')->count());
        $this->assertStringNotContainsString('Given-In-Chat-7', (string) DB::table('chat_actions')->where('id', $card[0]['id'])->value('body'));
    }

    public function test_an_empty_body_is_sent_back_to_the_model_instead_of_being_staged(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $base = '/api/v1/organizations/'.$org->id.'/chat';
        $campaigns = '/api/v1/organizations/'.$org->id.'/campaigns';
        $this->model([]);
        $id = $this->postJson($base.'/conversations', [])->assertCreated()->json('data.id');
        $this->model([
            fn () => self::toolCall('change_api', ['method' => 'POST', 'path' => $campaigns, 'summary' => 'Create FE']),
            fn () => self::toolCall('change_api', ['method' => 'POST', 'path' => $campaigns, 'summary' => 'Create FE', 'body' => '{"code":"FE","name":"FE","kind":"outreach"}']),
            fn () => self::say('Confirm karein.'),
        ]);
        $sent = $this->postJson($base.'/conversations/'.$id.'/messages', ['content' => 'FE bana do'])->assertOk()->json('data');
        $cards = array_values(array_filter($sent['items'], fn ($i) => $i['type'] === 'action'));
        $this->assertCount(1, $cards, 'only the request with a body reached the member');
        $this->assertSame(['code' => 'FE', 'kind' => 'outreach', 'name' => 'FE'], json_decode((string) DB::table('chat_actions')->where('id', $cards[0]['id'])->value('body'), true));
        $toolText = implode(' ', array_column(array_filter($this->seen[1]['messages'], fn ($m) => ($m['role'] ?? '') === 'tool'), 'content'));
        $this->assertStringContainsString('body is empty', $toolText);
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
            fn () => self::toolCall('change_api', ['method' => 'POST', 'path' => '/api/v1/identity/users', 'summary' => 'secret', 'body' => ['name' => 'A', 'api_key' => 'longenough1']]),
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
