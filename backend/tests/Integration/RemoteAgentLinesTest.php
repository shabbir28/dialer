<?php

declare(strict_types=1);

namespace Tests\Integration;

use Illuminate\Support\Facades\DB;

final class RemoteAgentLinesTest extends WorkspaceTestCase
{
    private int $org;
    private int $campaign;

    private function boot(): void
    {
        [$admin, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($admin);
        $this->campaign = DB::table('campaigns')->insertGetId(['organization_id' => $this->org, 'code' => 'CAMP1', 'name' => 'Campaign one', 'kind' => 'outreach', 'provider_key' => 'prov_'.uniqid(), 'current_version' => 1]);
    }

    private function url(string $tail = ''): string
    {
        return '/api/v1/organizations/'.$this->org.'/remote-agent-lines'.$tail;
    }

    private function body(array $more = []): array
    {
        return ['user_start' => '15020', 'lines' => 20, 'conf_exten' => '33333', 'status' => 'ACTIVE', ...$more];
    }

    public function test_remote_agents_are_created_read_changed_and_deleted(): void
    {
        $this->boot();
        $made = $this->postJson($this->url(), $this->body(['campaign_id' => $this->campaign, 'server' => '10.0.0.5']))->assertCreated()->assertJsonPath('data.user_end', '15039')->assertJsonPath('data.revision', 1);
        $id = $made->json('data.id');
        $this->assertSame('CAMP1 - Campaign one', $made->json('data.campaign'));
        $this->assertSame('N', $made->json('data.on_hook_agent'));
        $this->assertCount(1, $this->getJson($this->url())->assertOk()->json('data'));
        $edit = fn (array $more) => array_diff_key($this->body($more), ['user_start' => 1]);
        $this->putJson($this->url('/'.$id), $edit(['lines' => 5, 'status' => 'INACTIVE', 'on_hook_agent' => 'Y', 'on_hook_ring_time' => 30, 'expected_revision' => 1]))->assertOk()
            ->assertJsonPath('data.user_end', '15024')->assertJsonPath('data.status', 'INACTIVE')->assertJsonPath('data.on_hook_agent', 'Y');
        $this->putJson($this->url('/'.$id), $edit(['expected_revision' => 1]))->assertStatus(409);
        $this->deleteJson($this->url('/'.$id))->assertOk();
        $this->getJson($this->url('/'.$id))->assertNotFound();
    }

    public function test_login_blocks_may_not_overlap_and_inputs_are_checked(): void
    {
        $this->boot();
        $first = $this->postJson($this->url(), $this->body())->assertCreated()->json('data.id');
        $this->postJson($this->url(), $this->body(['user_start' => '15039', 'lines' => 3]))->assertStatus(422);
        $this->postJson($this->url(), $this->body(['user_start' => '15010', 'lines' => 11]))->assertStatus(422);
        $this->postJson($this->url(), $this->body(['user_start' => '15040', 'lines' => 5]))->assertCreated();
        $this->putJson($this->url('/'.$first), array_diff_key($this->body(['lines' => 25, 'expected_revision' => 1]), ['user_start' => 1]))->assertStatus(422);
        foreach ([['user_start' => 'abc'], ['user_start' => '1234567890'], ['lines' => 0], ['lines' => 1000], ['status' => 'MAYBE'], ['conf_exten' => 'a b'], ['server' => 'x;y'], ['campaign_id' => 999999],
            ['groups' => ['NOPE']], ['on_hook_ring_time' => -1]] as $bad) {
            $this->postJson($this->url(), $this->body(['user_start' => '20000', ...$bad]))->assertStatus(422);
        }
        DB::table('inbound_groups')->insert(['organization_id' => $this->org, 'code' => 'SALES', 'name' => 'Sales', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson($this->url(), $this->body(['user_start' => '20000', 'groups' => ['SALES']]))->assertCreated()->assertJsonPath('data.groups.0', 'SALES');
    }

    public function test_another_workspace_cannot_see_the_agents(): void
    {
        $this->boot();
        $id = $this->postJson($this->url(), $this->body())->assertCreated()->json('data.id');
        [$other] = $this->member();
        $this->asMember($other);
        $this->getJson($this->url('/'.$id))->assertNotFound();
    }
}
