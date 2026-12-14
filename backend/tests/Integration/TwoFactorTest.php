<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\Totp;
use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TwoFactorTest extends WorkspaceTestCase
{
    private function enroll(User $user, string $password): array
    {
        $this->asMember($user);
        $this->postJson('/api/v1/auth/two-factor/setup', ['password' => 'wrong'])->assertUnprocessable();
        $secret = $this->postJson('/api/v1/auth/two-factor/setup', ['password' => $password])->assertOk()->json('data.secret');
        $this->postJson('/api/v1/auth/two-factor/confirm', ['code' => '000000'])->assertUnprocessable();
        $codes = $this->postJson('/api/v1/auth/two-factor/confirm', ['code' => Totp::code($secret, intdiv(time(), 30))])->assertOk()->json('data.recovery_codes');

        return [$secret, $codes];
    }

    public function test_sign_in_needs_the_second_factor_and_recovery_codes_work_once(): void
    {
        [$admin, $org] = $this->member('owner', 'admin');
        $password = Str::random(30);
        $user = User::create(['email' => Str::uuid().'@example.test', 'name' => 'Synthetic', 'password' => $password, 'platform_role' => 'admin'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => 'owner']);
        [$secret, $codes] = $this->enroll($user, $password);
        self::assertCount(8, $codes);
        $this->getJson('/api/v1/auth/two-factor')->assertJsonPath('data.enabled', true)->assertJsonPath('data.recovery_codes_remaining', 8);
        self::assertStringNotContainsString($secret, (string) DB::table('users')->where('id', $user->id)->value('two_factor_secret'));

        app('auth')->forgetGuards();
        $this->flushSession();
        $login = fn (array $extra = []) => $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => $password, ...$extra]);
        $login()->assertUnprocessable()->assertJsonPath('error.details.code.0', 'two_factor_required');
        $login(['code' => '123456'])->assertUnprocessable();
        // The confirmation already used the current step, so a later step is needed; recovery codes cover that here.
        $login(['code' => $codes[0]])->assertOk();
        app('auth')->forgetGuards();
        $this->flushSession();
        $login(['code' => $codes[0]])->assertUnprocessable(); // single use

        // Administrators can clear it for a locked-out user.
        $this->asMember($admin);
        $this->postJson('/api/v1/identity/users/'.$user->id.'/two-factor/reset')->assertOk();
        self::assertNull(DB::table('users')->where('id', $user->id)->value('two_factor_secret'));
        app('auth')->forgetGuards();
        $this->flushSession();
        $login()->assertOk();
    }

    public function test_disabling_needs_password_and_code_and_an_agent_cannot_reset_others(): void
    {
        [$admin, $org] = $this->member('owner', 'admin');
        $password = Str::random(30);
        $user = User::create(['email' => Str::uuid().'@example.test', 'name' => 'Synthetic', 'password' => $password, 'platform_role' => 'agent'])->refresh();
        [, $codes] = $this->enroll($user, $password);
        $this->postJson('/api/v1/auth/two-factor/disable', ['password' => $password, 'code' => '111111'])->assertUnprocessable();
        $this->postJson('/api/v1/identity/users/'.$admin->id.'/two-factor/reset')->assertForbidden();
        $this->postJson('/api/v1/auth/two-factor/disable', ['password' => $password, 'code' => $codes[1]])->assertOk();
        $this->getJson('/api/v1/auth/two-factor')->assertJsonPath('data.enabled', false);
        self::assertSame(2, DB::table('identity_audit_events')->whereIn('action', ['identity.two-factor.enabled', 'identity.two-factor.disabled'])->where('actor_id', $user->id)->count());
    }
}
