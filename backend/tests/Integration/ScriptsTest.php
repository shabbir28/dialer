<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ScriptsTest extends WorkspaceTestCase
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
        return '/api/v1/organizations/'.$this->org.'/scripts'.$tail;
    }

    private function body(array $more = []): array
    {
        return ['code' => 'WELCOME', 'name' => 'Welcome call', 'active' => 'Y', 'text' => '<b>Hello --A--first_name--B-- --A--last_name--B--</b>, this is --A--fullname--B--.', ...$more];
    }

    private function lead(array $attributes, ?int $list = null): int
    {
        $list ??= DB::table('lead_lists')->insertGetId(['organization_id' => $this->org, 'name' => 'Script list', 'fields' => '[]']);

        return DB::table('lead_records')->insertGetId(['organization_id' => $this->org, 'list_id' => $list, 'subject_ref' => 'sub_'.Str::lower(Str::random(8)),
            'attributes' => json_encode($attributes), 'provenance' => 'lab']);
    }

    public function test_scripts_are_created_read_changed_and_deleted(): void
    {
        $this->boot();
        $this->postJson($this->url(), $this->body(['comments' => 'First']))->assertCreated()->assertJsonPath('data.code', 'WELCOME')->assertJsonPath('data.revision', 1);
        $this->postJson($this->url(), $this->body())->assertStatus(422);
        $this->postJson($this->url(), $this->body(['code' => 'bad code!']))->assertStatus(422);
        $this->assertCount(1, $this->getJson($this->url())->assertOk()->json('data'));
        $this->assertStringContainsString('--A--first_name--B--', $this->getJson($this->url('/WELCOME'))->assertOk()->json('data.text'));

        $edit = fn (array $more) => array_diff_key($this->body($more), ['code' => 1]);
        $this->putJson($this->url('/WELCOME'), $edit(['name' => 'Renamed', 'active' => 'N', 'expected_revision' => 1]))->assertOk()
            ->assertJsonPath('data.revision', 2)->assertJsonPath('data.active', 'N');
        $this->putJson($this->url('/WELCOME'), $edit(['expected_revision' => 1]))->assertStatus(409);
        $this->deleteJson($this->url('/WELCOME'))->assertOk();
        $this->getJson($this->url('/WELCOME'))->assertNotFound();
        $this->assertContains('first_name', $this->getJson($this->url('/variables'))->json('data.variables'));
    }

    public function test_the_preview_fills_the_lead_values_and_escapes_them(): void
    {
        $this->boot();
        $lead = $this->lead(['first_name' => 'Ana', 'last_name' => '<script>alert(1)</script>']);
        $html = $this->postJson($this->url('/preview'), ['text' => $this->body()['text'], 'lead_id' => $lead])->assertOk()->json('data.html');
        $this->assertStringContainsString('Hello Ana &lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('this is '.$this->admin->name, $html);
        $this->assertStringContainsString('<b>', $html, 'the script\'s own markup stays');
        $this->assertStringContainsString('Hello  </b>, this', $this->postJson($this->url('/preview'), ['text' => $this->body()['text']])->json('data.html'));
    }

    public function test_an_agent_reads_the_script_of_the_list_group_or_campaign(): void
    {
        $this->boot();
        $this->postJson($this->url(), $this->body())->assertCreated();
        $this->postJson($this->url(), $this->body(['code' => 'LISTONE', 'text' => 'List script for --A--first_name--B--']))->assertCreated();
        $this->postJson($this->url(), $this->body(['code' => 'OFF', 'active' => 'N']))->assertCreated();
        $branch = DB::table('organization_branches')->insertGetId(['organization_id' => $this->org, 'name' => 'Main']);
        $team = DB::table('organization_teams')->insertGetId(['organization_id' => $this->org, 'branch_id' => $branch, 'name' => 'Closers']);
        $campaign = $this->postJson('/api/v1/organizations/'.$this->org.'/campaigns', ['code' => 'S'.Str::upper(Str::random(5)), 'name' => 'Scripted', 'kind' => 'outreach',
            'options' => ['vicidial' => ['script_id' => 'WELCOME']]])->assertCreated()->json('data.id');
        $id = $this->postJson('/api/v1/identity/users', ['name' => 'Script agent', 'email' => 'sa.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678',
            'role' => 'agent', 'organization_id' => $this->org])->assertCreated()->json('data.id');
        $this->putJson('/api/v1/organizations/'.$this->org.'/campaign-assignments/'.$id, ['campaign_ids' => [$campaign]])->assertOk();
        DB::table('organization_memberships')->where('organization_id', $this->org)->where('user_id', $id)->update(['team_id' => $team]);
        $list = DB::table('lead_lists')->insertGetId(['organization_id' => $this->org, 'name' => 'L', 'fields' => '[]']);
        $lead = $this->lead(['first_name' => 'Ben', 'last_name' => 'Roe', 'phone_number' => '+1 555 010 7777'], $list);

        $this->asMember(User::find($id));
        $read = fn (array $q = []) => $this->getJson('/api/v1/organizations/'.$this->org.'/softphone/script'.($q ? '?'.http_build_query($q) : ''))->assertOk()->json('data.script');
        $script = $read(['lead_id' => $lead]);
        $this->assertSame('WELCOME', $script['code']);
        $this->assertSame('campaign', $script['source']);
        $this->assertStringContainsString('Hello Ben Roe', $script['html']);
        $this->assertStringContainsString('this is Script agent', $script['html']);

        $this->assertStringContainsString('Hello Ben Roe', $read(['number' => '(555) 010-7777'])['html'], 'the lead is found by the number the softphone dialed');

        $this->asMember($this->admin);
        $this->putJson('/api/v1/organizations/'.$this->org.'/teams/'.$team.'/vicidial', ['expected_version' => 0, 'settings' => ['script_id' => 'LISTONE']])->assertOk();
        $this->asMember(User::find($id));
        $this->assertSame('group', $read(['lead_id' => $lead])['source']);

        DB::table('configuration_records')->insert(['organization_id' => $this->org, 'kind' => 'list-vicidial', 'name' => (string) $list, 'fields' => json_encode(['agent_script_override' => 'WELCOME']), 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('list', $read(['lead_id' => $lead])['source']);

        DB::table('configuration_records')->where('kind', 'list-vicidial')->update(['fields' => json_encode(['agent_script_override' => 'OFF'])]);
        $this->assertSame('group', $read(['lead_id' => $lead])['source'], 'an inactive script is skipped');
    }

    public function test_a_script_of_another_admin_group_is_hidden_and_a_viewer_cannot_change_scripts(): void
    {
        $this->boot();
        $branch = DB::table('organization_branches')->insertGetId(['organization_id' => $this->org, 'name' => 'Main']);
        $team = DB::table('organization_teams')->insertGetId(['organization_id' => $this->org, 'branch_id' => $branch, 'name' => 'Only']);
        $this->postJson($this->url(), $this->body(['code' => 'PRIVATE', 'user_group_id' => $team]))->assertCreated()->assertJsonPath('data.user_group', 'Only');
        $this->postJson($this->url(), $this->body(['user_group_id' => 99999999, 'code' => 'BADGROUP']))->assertStatus(422);

        [$other] = $this->member('owner', 'operator');
        DB::table('organization_memberships')->insert(['organization_id' => $this->org, 'user_id' => $other->id, 'role' => 'manager']);
        $this->asMember($other);
        $this->getJson($this->url('/PRIVATE'))->assertNotFound();

        [$agent] = $this->member('owner', 'agent');
        DB::table('organization_memberships')->insert(['organization_id' => $this->org, 'user_id' => $agent->id, 'role' => 'manager']);
        $this->asMember($agent);
        $this->postJson($this->url(), $this->body(['code' => 'NOPE']))->assertForbidden();
    }
}
