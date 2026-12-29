<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use App\Modules\Identity\UserLevels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class UserLevelsTest extends WorkspaceTestCase
{
    private function person(string $role, ?int $level = null): array
    {
        $password = Str::random(30);
        $user = User::create(['email' => Str::uuid().'@example.test', 'name' => 'Synthetic '.$role, 'password' => $password, 'platform_role' => $role])->refresh();
        if ($level !== null) {
            DB::table('users')->where('id', $user->id)->update(['user_level' => $level]);
            $user->refresh();
        }

        return [$user, $password];
    }

    public function test_levels_default_from_the_role_and_are_stored_when_set(): void
    {
        [$super] = $this->person('admin');
        [$operator] = $this->person('operator');
        [$agent] = $this->person('agent');
        self::assertSame([8, 7, 1], [UserLevels::for($super), UserLevels::for($operator), UserLevels::for($agent)]);
        $this->asMember($super);
        $this->patchJson('/api/v1/identity/users/'.$agent->id, ['level' => 3])->assertOk()->assertJsonPath('data.level', 3)->assertJsonPath('data.level_name', 'Team Lead');
        $this->patchJson('/api/v1/identity/users/'.$agent->id, ['level' => 9])->assertUnprocessable();   // the scale ends at 8
        $this->patchJson('/api/v1/identity/users/'.$agent->id, ['level' => 10])->assertUnprocessable();
        $this->patchJson('/api/v1/identity/users/'.$agent->id, ['level' => 0])->assertUnprocessable();
        $this->patchJson('/api/v1/identity/users/'.$super->id, ['level' => 5])->assertUnprocessable(); // Super Admin is fixed at 8
        self::assertSame(1, DB::table('identity_audit_events')->where('action', 'identity.user.level.changed')->where('resource_id', (string) $agent->id)->count());
    }

    public function test_nobody_can_raise_someone_to_or_above_their_own_level(): void
    {
        [$manager] = $this->person('operator', 6);
        [$peer] = $this->person('agent', 5);
        [$boss] = $this->person('agent', 6);
        $org = DB::table('organizations')->insertGetId(['name' => 'Levels']);
        foreach ([$manager, $peer, $boss] as $member) {
            DB::table('organization_memberships')->insert(['organization_id' => $org, 'user_id' => $member->id, 'role' => 'viewer']);
        }
        self::assertFalse(UserLevels::mayAssign($manager, $peer, 6)); // not to their own level
        self::assertFalse(UserLevels::mayAssign($manager, $boss, 2)); // not someone at their own level
        self::assertFalse(UserLevels::mayAssign($manager, $manager, 1)); // not themselves
        self::assertTrue(UserLevels::mayAssign($manager, $peer, 4));
        // An Admin edits everybody but a Super Admin, yet still cannot lift anyone to or above their own level.
        $this->asMember($manager);
        $this->patchJson('/api/v1/identity/users/'.$peer->id, ['level' => 4])->assertOk();
        $this->patchJson('/api/v1/identity/users/'.$peer->id, ['level' => 6])->assertUnprocessable();
    }

    public function test_suspension_blocks_sign_in_and_ends_sessions_until_resumed_and_history_is_kept(): void
    {
        [$super] = $this->person('admin');
        [$agent, $password] = $this->person('agent');
        $this->asMember($super);
        $this->postJson('/api/v1/identity/users/'.$agent->id.'/suspend')->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->postJson('/api/v1/identity/users/'.$agent->id.'/suspend')->assertForbidden(); // already suspended
        $this->postJson('/api/v1/identity/users/'.$super->id.'/suspend')->assertForbidden();
        app('auth')->forgetGuards();
        $this->flushSession();
        $this->postJson('/api/v1/auth/login', ['email' => $agent->email, 'password' => $password])->assertUnauthorized();
        $this->asMember($super);
        $this->postJson('/api/v1/identity/users/'.$agent->id.'/resume')->assertOk()->assertJsonPath('data.status', 'active');
        app('auth')->forgetGuards();
        $this->flushSession();
        $this->postJson('/api/v1/auth/login', ['email' => $agent->email, 'password' => $password])->assertOk()->assertJsonPath('data.level', 1);
        $this->asMember($super);
        $outcomes = collect($this->getJson('/api/v1/identity/users/'.$agent->id.'/login-history')->assertOk()->json('data'))->pluck('outcome')->all();
        self::assertSame(['success', 'failed'], $outcomes);
        $this->asMember($agent);
        $this->getJson('/api/v1/auth/login-history')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/identity/users/'.$super->id.'/login-history')->assertForbidden();
        self::assertSame(2, DB::table('identity_audit_events')->whereIn('action', ['identity.user.suspended', 'identity.user.resumed'])->count());
    }
}
