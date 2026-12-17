<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\PlatformRole;
use App\Modules\Identity\User;
use Illuminate\Support\Facades\DB;

final class ProvisionTeamAccountsTest extends WorkspaceTestCase
{
    private function run_command(int $organization, string $actor): void
    {
        $this->artisan('identity:provision-team-accounts', ['--organization' => $organization, '--actor' => $actor, '--password' => 'Team-Pass-2026-xyz'])->assertSuccessful();
    }

    public function test_the_team_accounts_get_their_roles_every_campaign_and_the_command_is_repeatable(): void
    {
        [$admin, $org] = $this->member('owner');
        foreach (['TA1', 'TA2'] as $code) {
            DB::table('campaigns')->insert(['organization_id' => $org->id, 'code' => $code, 'name' => $code, 'kind' => 'outreach', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->app->instance('env', 'local');
        $this->run_command($org->id, $admin->email);

        $campaign = User::where('email', 'campaign.admin@goconnectivo.com')->firstOrFail();
        $operations = User::where('email', 'operations.admin@goconnectivo.com')->firstOrFail();
        $qa = User::where('email', 'qa@goconnectivo.com')->firstOrFail();
        self::assertContains('carriers.read', $campaign->permissions());
        self::assertContains('qa.review', $qa->permissions());
        self::assertNotContains('identity.users.read', $qa->permissions());   // a reviewer is not an administrator
        self::assertNotContains('campaigns.manage', $operations->permissions());
        $ids = DB::table('campaigns')->where('organization_id', $org->id)->pluck('id')->all();
        foreach ([$campaign, $operations] as $person) {
            self::assertEqualsCanonicalizing($ids, DB::table('campaign_assignments')->where('user_id', $person->id)->pluck('campaign_id')->all());
        }
        self::assertSame(0, DB::table('campaign_assignments')->where('user_id', $qa->id)->count());
        self::assertSame(1, DB::table('organization_memberships')->where('user_id', $qa->id)->where('organization_id', $org->id)->count());

        // Repeating changes nothing, but a campaign made since is added to the two administrators.
        DB::table('campaigns')->insert(['organization_id' => $org->id, 'code' => 'TA3', 'name' => 'TA3', 'kind' => 'outreach', 'created_at' => now(), 'updated_at' => now()]);
        $this->run_command($org->id, $admin->email);
        self::assertSame(1, User::where('email', 'qa@goconnectivo.com')->count());
        self::assertSame(3, DB::table('campaign_assignments')->where('user_id', $campaign->id)->count());
        self::assertSame(3, PlatformRole::query()->whereIn('name_key', ['campaign admin', 'operations admin', 'qa'])->count());
    }

    public function test_the_command_refuses_to_run_outside_a_local_environment(): void
    {
        $this->member('owner');
        $this->artisan('identity:provision-team-accounts')->assertFailed();
    }
}
