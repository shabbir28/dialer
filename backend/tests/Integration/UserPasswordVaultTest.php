<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class UserPasswordVaultTest extends WorkspaceTestCase
{
    private function create(int $org, string $password = 'Worker-12345678'): int
    {
        return (int) $this->postJson('/api/v1/identity/users', ['name' => 'Worker', 'email' => 'w.'.Str::lower(Str::random(8)).'@goconnectivo.com', 'password' => $password,
            'role' => 'agent', 'organization_id' => $org])->assertCreated()->json('data.id');
    }

    public function test_a_super_admin_reads_a_password_back_only_after_confirming_their_own(): void
    {
        [$super, $org] = $this->member();
        $super->forceFill(['password' => 'Super-Pass-12345'])->save();
        $this->asMember($super);
        $id = $this->create($org->id);

        $this->postJson('/api/v1/identity/users/'.$id.'/password', ['current_password' => 'wrong-password'])->assertUnprocessable();
        $this->postJson('/api/v1/identity/users/'.$id.'/password', [])->assertUnprocessable();
        $this->postJson('/api/v1/identity/users/'.$id.'/password', ['current_password' => 'Super-Pass-12345'])->assertOk()
            ->assertJsonPath('data.stored', true)->assertJsonPath('data.password', 'Worker-12345678');
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'identity.user.password.revealed', 'resource_id' => (string) $id]);
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'identity.user.password.reveal_refused', 'resource_id' => (string) $id]);
        // At rest it is encrypted, never the plain text, and it is not part of any listing.
        self::assertStringNotContainsString('Worker-12345678', (string) DB::table('users')->where('id', $id)->value('password_vault'));
        self::assertStringNotContainsString('password_vault', json_encode($this->getJson('/api/v1/identity/users?per_page=100')->json()));
    }

    public function test_an_account_with_nothing_stored_says_so_and_nobody_but_a_super_admin_may_ask(): void
    {
        [$super, $org] = $this->member();
        $super->forceFill(['password' => 'Super-Pass-12345'])->save();
        $this->asMember($super);
        $id = $this->create($org->id);
        DB::table('users')->where('id', $id)->update(['password_vault' => null]);
        $this->postJson('/api/v1/identity/users/'.$id.'/password', ['current_password' => 'Super-Pass-12345'])->assertOk()
            ->assertJsonPath('data.stored', false)->assertJsonPath('data.password', null);

        $operator = User::create(['name' => 'Operator', 'email' => Str::uuid().'@goconnectivo.com', 'password' => 'Operator-Pass-123', 'platform_role' => 'operator'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $operator->id, 'role' => 'manager']);
        $this->asMember($operator);
        $this->postJson('/api/v1/identity/users/'.$id.'/password', ['current_password' => 'Operator-Pass-123'])->assertForbidden();
    }

    public function test_one_viewing_code_unblurs_every_password_and_only_a_super_admin_may_use_it(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $id = $this->create($org->id);
        $other = $this->create($org->id, 'Second-Pass-12345');
        DB::table('users')->where('id', $other)->update(['password_vault' => null]);

        $this->postJson('/api/v1/identity/users/passwords', ['code' => 'View-Code-12345'])->assertUnprocessable();
        \App\Modules\Identity\PasswordViewingCode::set('View-Code-12345');
        $this->postJson('/api/v1/identity/users/passwords', ['code' => 'wrong-code-1'])->assertUnprocessable();
        $this->postJson('/api/v1/identity/users/passwords', [])->assertUnprocessable();
        $response = $this->postJson('/api/v1/identity/users/passwords', ['code' => 'View-Code-12345'])->assertOk()
            ->assertJsonPath('data.passwords.'.$id, 'Worker-12345678')->assertJsonPath('data.passwords.'.$other, null);
        self::assertStringNotContainsString('View-Code-12345', (string) DB::table('platform_settings')->where('key', 'users.password_view_hash')->value('value'));
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'identity.user.passwords.revealed']);
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'identity.user.passwords.reveal_refused']);
        self::assertStringNotContainsString('Worker-12345678', (string) DB::table('identity_audit_events')->get()->toJson());

        $operator = User::create(['name' => 'Operator', 'email' => Str::uuid().'@goconnectivo.com', 'password' => 'Operator-Pass-123', 'platform_role' => 'operator'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $operator->id, 'role' => 'manager']);
        $this->asMember($operator);
        $this->postJson('/api/v1/identity/users/passwords', ['code' => 'View-Code-12345'])->assertForbidden();
    }

    public function test_an_edit_changes_email_and_password_and_signs_the_person_out(): void
    {
        [$super, $org] = $this->member();
        $super->forceFill(['password' => 'Super-Pass-12345'])->save();
        $this->asMember($super);
        $id = $this->create($org->id);
        $other = User::query()->where('id', '<>', $id)->where('id', '<>', $super->id)->value('email');
        $before = (int) User::find($id)->session_version;

        $new = 'new.'.Str::lower(Str::random(6)).'@goconnectivo.com';
        $this->patchJson('/api/v1/identity/users/'.$id, ['email' => $new, 'password' => 'Changed-Pass-9876'])->assertOk()->assertJsonPath('data.email', $new);
        $row = User::find($id);
        self::assertSame($before + 1, (int) $row->session_version);
        self::assertSame('Changed-Pass-9876', $row->rememberedPassword());
        self::assertTrue(\Illuminate\Support\Facades\Hash::check('Changed-Pass-9876', $row->password));
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'identity.user.password.changed', 'resource_id' => (string) $id]);
        $this->patchJson('/api/v1/identity/users/'.$id, ['password' => 'short'])->assertUnprocessable();
        $this->patchJson('/api/v1/identity/users/'.$id, ['email' => $super->email])->assertUnprocessable();
    }

    public function test_everyone_but_a_super_admin_can_be_edited_by_an_admin_and_a_super_admin_only_by_a_super_admin(): void
    {
        [$super, $org] = $this->member();
        $this->asMember($super);
        $agent = $this->create($org->id);
        $operator = User::create(['name' => 'Operator', 'email' => Str::uuid().'@goconnectivo.com', 'password' => 'Operator-Pass-123', 'platform_role' => 'operator'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $operator->id, 'role' => 'manager']);

        $this->asMember($operator);
        $this->patchJson('/api/v1/identity/users/'.$agent, ['name' => 'Renamed'])->assertOk();
        $this->patchJson('/api/v1/identity/users/'.$super->id, ['name' => 'Hacked'])->assertNotFound();   // a Super Admin is not even listed for an Admin
        $this->postJson('/api/v1/identity/users/'.$super->id.'/revoke-sessions', [])->assertNotFound();
        self::assertNotSame('Hacked', User::find($super->id)->name);

        $this->asMember($super);
        $this->patchJson('/api/v1/identity/users/'.$operator->id, ['name' => 'By Super'])->assertOk();
    }
}
