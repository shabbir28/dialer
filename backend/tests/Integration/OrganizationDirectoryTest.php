<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use App\Modules\Provider\ProviderRead;
use App\Modules\Provider\ProviderUnavailable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OrganizationDirectoryTest extends TestCase
{
    use DatabaseTransactions;

    private function actor(string $role = "operator"): User
    {
        return User::create([
            "name" => "Synthetic " . $role,
            "email" => Str::uuid() . "@example.test",
            "platform_role" => $role,
            "password" => Str::random(40),
        ])->refresh();
    }

    private function signIn(User $actor): void
    {
        $this->app["auth"]->forgetGuards();
        $this->actingAs($actor, "web")->withSession([
            "identity.version" => $actor->session_version,
            "identity.expires_at" => now()->addMinutes(10)->timestamp,
        ]);
    }

    private function makeOrganization(User $owner, string $name): string
    {
        $this->signIn($owner);
        $id = $this->postJson("/api/v1/organizations", ["name" => $name])
            ->assertCreated()
            ->assertJsonPath("data.role", "owner")
            ->json("data.id");
        return "/api/v1/organizations/" . $id;
    }

    public function test_policy_independently_checks_platform_role_and_active_membership(): void
    {
        $actor = $this->actor("auditor");
        $scope = \App\Modules\Organizations\Organization::create(["name" => "Fixture scope"]);
        $scope->members()->attach($actor->id, ["role" => "owner"]);
        $policy = new \App\Modules\Organizations\OrganizationPolicy();
        self::assertTrue($policy->view($actor, $scope));
        self::assertFalse($policy->manage($actor, $scope));
        self::assertFalse($policy->own($actor, $scope));
        $actor->forceFill(["active" => false])->save();
        self::assertFalse($policy->view($actor, $scope));
    }

    public function test_scoped_crud_membership_and_deletion_constraints(): void
    {
        $owner = $this->actor("admin");
        $manager = $this->actor();
        $viewer = $this->actor();
        $foreign = $this->makeOrganization($this->actor("admin"), "Other");
        $foreignBranch = $this->postJson($foreign . "/branches", ["name" => "Central"])
            ->assertCreated()
            ->json("data.id");
        $home = $this->makeOrganization($owner, "Home");
        $branch = $this->postJson($home . "/branches", ["name" => "Central"])
            ->assertCreated()
            ->json("data.id");
        $this->postJson($home . "/branches", ["name" => "Central"])->assertConflict();
        $this->postJson($home . "/teams", [
            "branch_id" => $foreignBranch,
            "name" => "Foreign",
        ])->assertNotFound();
        $this->getJson($foreign)->assertNotFound();
        $this->patchJson($foreign . "/branches/" . $foreignBranch, ["name" => "Change"])->assertNotFound();
        $this->getJson("/api/v1/organizations")->assertOk()->assertJsonPath("meta.total", 1);
        $team = $this->postJson($home . "/teams", ["name" => "Day", "branch_id" => $branch])
            ->assertCreated()
            ->json("data.id");
        $this->postJson($home . "/memberships", [
            "user_id" => $manager->id,
            "role" => "manager",
            "team_id" => $team,
        ])->assertCreated();
        $this->postJson($home . "/memberships", [
            "user_id" => $viewer->id,
            "role" => "viewer",
        ])->assertCreated();
        $this->getJson($home)->assertOk()->assertJsonPath("data.name", "Home");
        $this->getJson($home . "/branches/" . $branch)->assertOk()->assertJsonPath("data.id", $branch);
        $this->patchJson($home . "/branches/" . $branch, ["name"=>"West"])->assertOk()->assertJsonPath("data.name","West");
        $this->getJson($home . "/branches")->assertOk()->assertJsonPath("meta.total", 1)->assertJsonPath("data.0.id", $branch);
        $this->getJson($home . "/teams")->assertOk()->assertJsonPath("data.0.id", $team)->assertJsonPath("data.0.branch_id", $branch);
        $this->getJson($home . "/memberships/" . $manager->id)->assertOk()
            ->assertJsonPath("data.id", $manager->id)->assertJsonPath("data.team_id", $team)->assertJsonPath("data.role","manager");
        $this->getJson($foreign . "/branches")->assertNotFound();
        $this->getJson($foreign . "/teams")->assertNotFound();
        $this->getJson($foreign . "/memberships/" . $manager->id)->assertNotFound();
        $this->getJson($home . "/memberships?per_page=1&page=2")
            ->assertOk()
            ->assertJsonCount(1, "data")
            ->assertJsonPath("meta.total", 3);
        $this->deleteJson($home . "/memberships/" . $owner->id)->assertConflict();
        $this->patchJson($home . "/memberships/" . $owner->id, ["role" => "viewer"])->assertConflict();
        $this->deleteJson($home . "/teams/" . $team)->assertConflict();
        $this->deleteJson($home . "/branches/" . $branch)->assertConflict();
        $this->signIn($viewer);
        $this->getJson($home . "/teams/" . $team)->assertOk();
        $this->postJson($home . "/branches", ["name" => "Denied"])->assertForbidden();
        $this->signIn($manager);
        $this->patchJson($home . "/teams/" . $team, ["name" => "Night"])
            ->assertOk()
            ->assertJsonPath("data.name", "Night");
        $this->patchJson($home . "/memberships/" . $viewer->id, ["role" => "owner"])->assertForbidden();
        $this->signIn($owner);
        $this->patchJson($home . "/memberships/" . $manager->id, ["team_id" => null])
            ->assertOk()
            ->assertJsonPath("data.team_id", null);
        $this->deleteJson($home . "/teams/" . $team)->assertOk();
        $this->deleteJson($home . "/branches/" . $branch)->assertOk();
        $this->deleteJson($home . "/memberships/" . $viewer->id)->assertOk();
        $this->deleteJson($home)->assertOk();
        $this->getJson($home)->assertNotFound();
        $this->getJson("/api/v1/organizations")->assertJsonPath("meta.total", 0);
    }

    public function test_versioned_settings_keep_history_and_write_audit_atomically(): void
    {
        $owner = $this->actor("admin");
        $home = $this->makeOrganization($owner, "Time lab");
        $requestId = (string) Str::uuid();
        $this->getJson($home . "/settings")
            ->assertOk()
            ->assertJsonPath("data.version", 0);
        $settings = ["expected_version" => 0, "timezone" => "Asia/Karachi", "week_start" => "sunday"];
        $this->postJson($home . "/settings", [
            ...$settings,
            "timezone" => "Nowhere/Test",
        ])->assertUnprocessable();
        $this->postJson($home . "/settings", [...$settings, "untrusted" => true])->assertUnprocessable();
        $this->postJson($home . "/settings", $settings, ["X-Request-ID" => $requestId])
            ->assertCreated()
            ->assertJsonPath("data.version", 1);
        $this->assertDatabaseHas("identity_audit_events", [
            "actor_id" => $owner->id,
            "action" => "settings.revised",
            "request_id" => $requestId,
        ]);
        $this->postJson($home . "/settings", $settings)->assertConflict();
        $this->postJson($home . "/settings", [
            ...$settings,
            "expected_version" => 1,
            "timezone" => "UTC",
        ])->assertCreated();
        $this->getJson($home . "/settings/history")
            ->assertOk()
            ->assertJsonPath("data.0.version", 2)
            ->assertJsonPath("data.1.timezone", "Asia/Karachi")
            ->assertJsonPath("meta.total", 2);
        $this->getJson($home . "/settings/history?per_page=0")->assertUnprocessable();
    }

    public function test_postgresql_enforces_same_tenant_foreign_keys_even_outside_the_api(): void
    {
        $owner = $this->actor("admin");
        $a = $this->makeOrganization($owner, "A");
        $b = $this->makeOrganization($owner, "B");
        $branch = $this->postJson($b . "/branches", ["name" => "Other"])
            ->assertCreated()
            ->json("data.id");
        try {
            DB::transaction(
                fn() => DB::table("organization_teams")->insert([
                    "organization_id" => (int) basename($a),
                    "branch_id" => $branch,
                    "name" => "Cross-tenant",
                ]),
            );
            self::fail("Expected foreign-key violation");
        } catch (QueryException $e) {
            self::assertSame("23503", $e->getCode());
        }
    }

    public function test_provider_requires_membership_and_sanitizes_fixture_failures(): void
    {
        $owner = $this->actor("admin");
        $home = $this->makeOrganization($owner, "Read lab");
        $this->getJson($home . "/provider")
            ->assertOk()
            ->assertJsonPath("data.source", "synthetic")
            ->assertJsonCount(3, "data.agents");
        $this->getJson($home . "/provider?url=invalid")->assertUnprocessable();
        $this->signIn($this->actor("admin"));
        $this->getJson($home . "/provider")->assertNotFound();
        $this->signIn($owner);
        $provider = $this->mock(ProviderRead::class);
        $provider->shouldReceive("snapshot")->once()->andThrow(new ProviderUnavailable());
        $this->getJson($home . "/provider")
            ->assertServiceUnavailable()
            ->assertJsonPath("error.code", "service_unavailable")
            ->assertJsonMissingPath("error.details");
    }
}
