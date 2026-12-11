<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Inbound\InboundGroupSettings;
use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;

final class InboundGroupsTest extends WorkspaceTestCase
{
    private int $org;
    private User $admin;

    private function boot(): void
    {
        [$this->admin, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($this->admin);
    }

    private function url(string $tail = ''): string
    {
        return '/api/v1/organizations/'.$this->org.'/inbound-groups'.$tail;
    }

    private function body(array $more = []): array
    {
        return ['code' => 'SALES', 'name' => 'Sales line', 'active' => 'Y', ...$more];
    }

    public function test_in_groups_are_created_read_changed_and_deleted(): void
    {
        $this->boot();
        $created = $this->postJson($this->url(), $this->body(['settings' => ['queue_priority' => '50', 'group_color' => 'blue']]))->assertCreated()->assertJsonPath('data.revision', 1);
        $this->assertSame('50', $created->json('data.settings.queue_priority'));
        $this->assertSame('random', $created->json('data.settings.next_agent_call'), 'unsaved settings keep the screen default');
        $this->postJson($this->url(), $this->body())->assertStatus(422);
        $this->postJson($this->url(), $this->body(['code' => 'bad id']))->assertStatus(422);
        $this->postJson($this->url(), $this->body(['code' => 'BADSET', 'settings' => ['next_agent_call' => 'sideways']]))->assertStatus(422);
        $this->postJson($this->url(), $this->body(['code' => 'UNKNOWN', 'settings' => ['nope' => '1']]))->assertStatus(422);
        $this->assertCount(1, $this->getJson($this->url())->assertOk()->json('data'));

        $edit = fn (array $more) => array_diff_key($this->body($more), ['code' => 1]);
        $this->putJson($this->url('/SALES'), $edit(['name' => 'Renamed', 'active' => 'N', 'expected_revision' => 1]))->assertOk()
            ->assertJsonPath('data.revision', 2)->assertJsonPath('data.active', 'N');
        $this->putJson($this->url('/SALES'), $edit(['expected_revision' => 1]))->assertStatus(409);
        $this->deleteJson($this->url('/SALES'))->assertOk();
        $this->getJson($this->url('/SALES'))->assertNotFound();
    }

    public function test_agents_take_calls_with_a_rank_and_grade_and_only_members_may_be_added(): void
    {
        $this->boot();
        $this->postJson($this->url(), $this->body())->assertCreated();
        $edit = fn (array $agents) => ['name' => 'Sales line', 'active' => 'Y', 'expected_revision' => 1, 'agents' => $agents];
        $this->putJson($this->url('/SALES'), $edit([['user_id' => $this->admin->id, 'rank' => 5, 'grade' => 10]]))->assertOk()
            ->assertJsonPath('data.agent_count', 1)->assertJsonPath('data.agents.0.rank', 5);
        $this->putJson($this->url('/SALES'), ['name' => 'Sales line', 'active' => 'Y', 'expected_revision' => 2, 'agents' => [['user_id' => 999999, 'rank' => 0, 'grade' => 1]]])->assertStatus(422);
        $this->putJson($this->url('/SALES'), ['name' => 'Sales line', 'active' => 'Y', 'expected_revision' => 2, 'agents' => [['user_id' => $this->admin->id, 'rank' => 12, 'grade' => 1]]])->assertStatus(422);
        $this->putJson($this->url('/SALES'), ['name' => 'Sales line', 'active' => 'Y', 'expected_revision' => 2])->assertOk()->assertJsonPath('data.agent_count', 1);
        $this->assertSame(1, DB::table('inbound_group_agents')->count());
    }

    public function test_every_default_of_the_screen_is_a_valid_value(): void
    {
        $this->boot();
        $defaults = InboundGroupSettings::resolve([]);
        $this->postJson($this->url(), $this->body(['settings' => $defaults]))->assertCreated();
    }

    public function test_the_catalog_lists_every_screen_setting(): void
    {
        $this->boot();
        $sections = $this->getJson($this->url('/catalog'))->assertOk()->json('data.sections');
        $this->assertCount(count(InboundGroupSettings::sections()), $sections);
        $this->assertGreaterThan(150, count(InboundGroupSettings::catalog()));
    }
}
