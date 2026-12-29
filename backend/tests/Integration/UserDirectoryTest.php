<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\PlatformRole;
use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class UserDirectoryTest extends WorkspaceTestCase
{
    private function person(string $tag, string $role, ?int $level = null): User
    {
        $attributes = ['email' => $tag.'-'.Str::random(6).'@example.test', 'name' => 'Synthetic '.$tag, 'password' => Str::random(30), 'platform_role' => $role];
        if ($role === 'custom') {
            $attributes['platform_role_id'] = PlatformRole::create(['name' => 'Desk '.Str::random(6), 'name_key' => Str::random(12)])->getKey();
        }
        $user = User::create($attributes)->refresh();
        if ($level !== null) {
            DB::table('users')->where('id', $user->id)->update(['user_level' => $level]);
        }

        return $user->refresh();
    }

    private function emails(string $query): array
    {
        return collect($this->getJson('/api/v1/identity/users?'.$query)->assertOk()->json('data'))->pluck('email')->map(fn ($e) => explode('-', $e)[0])->sort()->values()->all();
    }

    public function test_the_directory_filters_by_search_role_level_status_and_two_factor(): void
    {
        [$super, $organization] = $this->member('owner', 'admin');
        $tag = 'dirt'.Str::lower(Str::random(6));
        $agent = $this->person($tag.'agent', 'agent');
        $lead = $this->person($tag.'lead', 'agent', 4);
        $custom = $this->person($tag.'cust', 'custom');
        $suspended = $this->person($tag.'susp', 'agent');
        DB::table('users')->where('id', $suspended->id)->update(['suspended_at' => now()]);
        DB::table('users')->where('id', $lead->id)->update(['two_factor_confirmed_at' => now()]);
        $this->asMember($super);

        self::assertSame([$tag.'agent', $tag.'cust', $tag.'lead', $tag.'susp'], $this->emails('search='.$tag));
        self::assertSame([$tag.'agent', $tag.'lead', $tag.'susp'], $this->emails('search='.$tag.'&role=agent'));
        self::assertSame([$tag.'cust'], $this->emails('search='.$tag.'&level=2')); // a custom role defaults to 2
        self::assertSame([$tag.'lead'], $this->emails('search='.$tag.'&level=4'));
        self::assertSame([$tag.'agent', $tag.'susp'], $this->emails('search='.$tag.'&level=1'));
        self::assertSame([$tag.'susp'], $this->emails('search='.$tag.'&status=suspended'));
        self::assertSame([$tag.'agent', $tag.'cust', $tag.'lead'], $this->emails('search='.$tag.'&status=active'));
        self::assertSame([$tag.'lead'], $this->emails('search='.$tag.'&two_factor=yes'));
        self::assertSame([], $this->emails('search='.$tag.'&role=auditor'));
        self::assertSame([$tag.'agent'], $this->emails('search='.$tag.'agent'));
        self::assertSame([], $this->emails('search=%25')); // wildcards are escaped, not matched
        $page = $this->getJson('/api/v1/identity/users?search='.$tag.'&per_page=2&page=2')->assertOk()->assertJsonPath('meta.total', 4)->assertJsonPath('meta.per_page', 2);
        self::assertCount(2, $page->json('data'));

        // A rejected value or an unknown field is refused, not ignored.
        $this->getJson('/api/v1/identity/users?level=12')->assertUnprocessable();
        $this->getJson('/api/v1/identity/users?role=root')->assertUnprocessable();
        $this->getJson('/api/v1/identity/users?status=gone')->assertUnprocessable();
        $this->getJson('/api/v1/identity/users?colour=red')->assertUnprocessable();
    }

    public function test_workspace_and_group_filters_use_only_workspaces_the_actor_belongs_to(): void
    {
        [$super, $organization] = $this->member('owner', 'admin');
        [, $foreign] = $this->member('owner', 'admin');
        $tag = 'wsp'.Str::lower(Str::random(6));
        $in = $this->person($tag.'in', 'agent');
        $out = $this->person($tag.'out', 'agent');
        $branch = DB::table('organization_branches')->insertGetId(['organization_id' => $organization->id, 'name' => 'Branch']);
        $teamId = DB::table('organization_teams')->insertGetId(['organization_id' => $organization->id, 'branch_id' => $branch, 'name' => 'Synthetic team']);
        DB::table('organization_memberships')->insert(['organization_id' => $organization->id, 'user_id' => $in->id, 'role' => 'viewer', 'team_id' => $teamId]);
        DB::table('organization_memberships')->insert(['organization_id' => $foreign->id, 'user_id' => $out->id, 'role' => 'viewer']);
        $this->asMember($super);
        self::assertSame([$tag.'in'], $this->emails('search='.$tag.'&organization_id='.$organization->id));
        self::assertSame([$tag.'in'], $this->emails('search='.$tag.'&team_id='.$teamId));
        // Someone else's workspace cannot be probed: it matches nobody.
        self::assertSame([], $this->emails('search='.$tag.'&organization_id='.$foreign->id));
        $row = collect($this->getJson('/api/v1/identity/users?search='.$tag.'in')->assertOk()->json('data'))->first();
        self::assertSame([['organization_id' => $organization->id, 'organization' => 'Local test organization', 'team_id' => $teamId, 'team' => 'Synthetic team']], $row['memberships']);
        $outRow = collect($this->getJson('/api/v1/identity/users?search='.$tag.'out')->assertOk()->json('data'))->first();
        self::assertSame([], $outRow['memberships']); // the foreign workspace's name is not disclosed
    }

    public function test_the_list_shows_last_sign_in_and_the_detail_adds_effective_permissions(): void
    {
        [$super] = $this->member('owner', 'admin');
        $agent = $this->person('dtl', 'agent');
        DB::table('login_events')->insert(['user_id' => $agent->id, 'outcome' => 'failed', 'created_at' => now()->subHour()]);
        DB::table('login_events')->insert(['user_id' => $agent->id, 'outcome' => 'success', 'created_at' => now()->subMinutes(5)]);
        $this->asMember($super);
        $detail = $this->getJson('/api/v1/identity/users/'.$agent->id)->assertOk()->assertJsonPath('data.two_factor', false)->json('data');
        self::assertNotNull($detail['last_login_at']);
        self::assertEqualsCanonicalizing(['agent-portal.read', 'softphone.read'], $detail['permissions']);
        $this->getJson('/api/v1/identity/users/999999999')->assertNotFound();
        DB::table('identity_audit_events')->insert(['actor_id' => $super->id, 'action' => 'identity.user.updated', 'scope' => 'platform', 'resource_id' => (string) $agent->id, 'request_id' => (string) Str::uuid()]);
        $trail = $this->getJson('/api/v1/identity/audit?resource_id='.$agent->id)->assertOk()->json('data');
        self::assertNotEmpty($trail);
        self::assertSame([(string) $agent->id], array_values(array_unique(array_column($trail, 'resource_id'))));
        $this->getJson('/api/v1/identity/audit?resource_id=abc')->assertUnprocessable();
    }

    public function test_an_administrator_opens_everybody_except_a_super_admin(): void
    {
        [$operator] = $this->member('owner', 'operator');
        $super = $this->person('boss', 'admin');
        $stranger = $this->person('stranger', 'agent'); // shares no campaign with the operator, still editable by an Admin of the same workspace
        DB::table('organization_memberships')->insert(['organization_id' => DB::table('organization_memberships')->where('user_id', $operator->id)->value('organization_id'), 'user_id' => $stranger->id, 'role' => 'viewer']);
        $this->asMember($operator);
        $this->getJson('/api/v1/identity/users/'.$super->id)->assertNotFound();
        $this->getJson('/api/v1/identity/users/'.$stranger->id)->assertOk();
    }
}
