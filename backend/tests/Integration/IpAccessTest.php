<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\SystemAdmin\IpAccessPolicy;
use Illuminate\Support\Facades\DB;

final class IpAccessTest extends WorkspaceTestCase
{
    private const POLICY = '/api/v1/security/ip-allowlist';
    private const OFFICE = '192.0.2.10';
    private const HOME = '2001:db8::20';

    public function test_only_super_admin_can_manage_the_site_policy(): void
    {
        $this->getJson(self::POLICY)->assertUnauthorized();
        foreach (['operator', 'agent', 'auditor'] as $role) {
            [$user] = $this->member('owner', $role);
            $this->asMember($user);
            $this->getJson(self::POLICY)->assertForbidden();
            $this->putJson(self::POLICY, [])->assertForbidden();
        }
        [$owner] = $this->member();
        $this->asMember($owner);
        $this->withServerVariables(['REMOTE_ADDR' => self::OFFICE]);
        $this->getJson(self::POLICY)->assertOk()->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.addresses', [])->assertJsonPath('data.current_ip', self::OFFICE);
        $this->getJson(self::POLICY.'?unexpected=1')->assertUnprocessable();
    }

    public function test_rules_are_atomic_and_reject_self_lockout_invalid_ips_and_stale_edits(): void
    {
        [$user] = $this->member();
        $this->asMember($user);
        $this->withServerVariables(['REMOTE_ADDR' => self::OFFICE]);
        $initial = IpAccessPolicy::current()->revision;
        $update = fn (array $ips, int $revision, bool $enabled = true) => $this->putJson(self::POLICY, [
            'enabled' => $enabled, 'addresses' => $ips, 'expected_revision' => $revision,
        ]);
        foreach ([[], [self::HOME], [self::OFFICE, 'office.invalid'], [self::OFFICE, '::ffff:192.0.2.10']] as $invalid) {
            $update($invalid, $initial)->assertUnprocessable();
        }
        $updated = $initial + 1;
        $update([self::OFFICE, '2001:0db8:0:0::20'], $initial)->assertOk()->assertJsonPath('data.revision', $updated)
            ->assertJsonPath('data.addresses', [self::OFFICE, self::HOME]);
        $update([self::OFFICE], $initial)->assertConflict();
        $update([self::HOME], $updated)->assertUnprocessable();
        $update([self::OFFICE, self::HOME], $updated)->assertOk()->assertJsonPath('data.revision', $updated);
        $this->assertDatabaseCount('ip_access_policies', 1);
        self::assertSame(1, DB::table('identity_audit_events')->where('actor_id', $user->id)
            ->where('action', 'security.ip_allowlist.updated')->count());
        $update([], $updated, false)->assertOk()->assertJsonPath('data.enabled', false);
    }

    public function test_each_allowed_address_keeps_a_description_of_where_it_is(): void
    {
        [$user] = $this->member();
        $this->asMember($user);
        $this->withServerVariables(['REMOTE_ADDR' => self::OFFICE]);
        $revision = IpAccessPolicy::current()->revision;
        $put = function (array $body) use (&$revision) {
            return $this->putJson(self::POLICY, $body + ['enabled' => false, 'expected_revision' => $revision]);
        };
        $put(['addresses' => [self::OFFICE, self::HOME], 'labels' => [' Karachi office ', null]])->assertOk()
            ->assertJsonPath('data.addresses', [self::OFFICE, self::HOME])->assertJsonPath('data.labels', ['Karachi office', '']);
        $revision++;
        // A changed description is a change of the policy; a description without its address, or too long, is refused.
        $put(['addresses' => [self::OFFICE, self::HOME], 'labels' => ['Karachi office', 'Home VPN']])->assertOk()->assertJsonPath('data.revision', $revision + 1);
        $revision++;
        $put(['addresses' => [self::OFFICE], 'labels' => ['a', 'b']])->assertUnprocessable();
        $put(['addresses' => [self::OFFICE], 'labels' => [str_repeat('x', 81)]])->assertUnprocessable();
        // Saved without descriptions (an older client): the addresses that stay keep theirs.
        $put(['addresses' => [self::HOME, self::OFFICE]])->assertOk()->assertJsonPath('data.labels', ['Home VPN', 'Karachi office']);
        $this->getJson(self::POLICY)->assertOk()->assertJsonPath('data.labels', ['Home VPN', 'Karachi office']);
    }

    public function test_enforcement_covers_bootstrap_sessions_api_keys_and_new_edge_connections(): void
    {
        [$admin] = $this->member();
        $this->asMember($admin);
        $this->withServerVariables(['REMOTE_ADDR' => self::OFFICE]);
        $initial = IpAccessPolicy::current()->revision;
        $this->putJson(self::POLICY, ['enabled' => true, 'addresses' => [self::OFFICE], 'expected_revision' => $initial])->assertOk();
        $this->get('/internal/network-access')->assertNoContent();
        $this->withServerVariables(['REMOTE_ADDR' => '::ffff:192.0.2.10'])->getJson(self::POLICY)->assertOk();
        $this->get('/api/v1/openapi.json')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => self::HOME])->withHeaders(['X-Forwarded-For' => self::OFFICE, 'X-Real-IP' => self::OFFICE]);
        // Another network sees what an address that does not exist gives (404), so it cannot tell that the site is here.
        foreach ([self::POLICY, '/api/v1/auth/me', '/api/v1/auth/csrf', '/api/v1/openapi.json',
            '/api/v1/integration-data/organizations/1/summary', '/api/v1/call-control/dids'] as $path) {
            $this->getJson($path)->assertNotFound()->assertJsonPath('error.code', 'not_found')->assertJsonPath('error.message', 'Not Found');
        }
        $this->postJson('/api/v1/auth/login', [])->assertNotFound()->assertJsonPath('error.code', 'not_found');
        // Nginx's own check (not reachable from outside) still refuses with 403, which is what auth_request needs.
        $this->getJson('/internal/network-access')->assertForbidden()->assertJsonPath('error.code', 'ip_not_allowed');
        $this->getJson('/api/v1/health')->assertOk();
        $this->artisan('security:allow-ip', ['address' => self::HOME])->assertSuccessful();
        $this->getJson(self::POLICY)->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.revision', $initial + 2);
        $this->get('/internal/network-access')->assertNoContent();
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'security.ip_allowlist.recovered', 'actor_id' => null]);
        $this->withServerVariables(['REMOTE_ADDR' => self::OFFICE])->getJson(self::POLICY)->assertOk();
        $this->putJson(self::POLICY, ['enabled' => true, 'addresses' => [self::OFFICE], 'expected_revision' => $initial + 2])->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => self::HOME])->get('/internal/network-access')->assertForbidden();
        IpAccessPolicy::query()->whereKey(1)->delete();
        $this->get('/internal/network-access')->assertServiceUnavailable();
    }

    public function test_a_super_admin_adds_a_blocked_network_for_good_from_the_secret_access_link(): void
    {
        // The tries are counted in the shared cache: start from none.
        foreach (['access-portal:all', 'access-portal:'.self::HOME, 'access-portal:198.51.100.9'] as $key) {
            \Illuminate\Support\Facades\RateLimiter::clear($key);
        }
        [$admin] = $this->member();
        $admin->forceFill(['password' => 'Portal-secret-123', 'name' => 'Owner Admin'])->save();
        [$operator] = $this->member('owner', 'operator');
        $operator->forceFill(['password' => 'Operator-secret-123'])->save();
        $this->asMember($admin);
        $this->withServerVariables(['REMOTE_ADDR' => self::OFFICE]);
        $revision = IpAccessPolicy::current()->revision;
        $this->putJson(self::POLICY, ['enabled' => true, 'addresses' => [self::OFFICE], 'labels' => ['Office'], 'expected_revision' => $revision])->assertOk()
            ->assertJsonPath('data.access_path', null);
        // No link yet: nothing answers there.
        $this->get('/access/'.str_repeat('a', 40))->assertNotFound();

        $path = $this->postJson(self::POLICY.'/access-link')->assertOk()->json('data.access_path');
        self::assertMatchesRegularExpression('~^/access/[A-Za-z0-9]{40}$~D', $path);
        $this->postJson(self::POLICY.'/access-link', ['unexpected' => 1])->assertUnprocessable();

        // From a blocked network: the site is hidden, the link shows its form; a wrong token is a plain 404.
        app('auth')->forgetGuards();
        $this->flushSession();
        $this->withServerVariables(['REMOTE_ADDR' => self::HOME]);
        $this->getJson('/api/v1/auth/me')->assertNotFound();
        $this->get(substr($path, 0, -1).'x')->assertNotFound();
        $form = $this->get($path)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertSee('Allow this network')->assertSee(self::HOME);
        self::assertStringContainsString('no-store', (string) $form->headers->get('Cache-Control'));
        $form->assertDontSee('Two-step code');

        // A wrong password, or an account that is not a super admin, adds nothing.
        $this->post($path, ['email' => $admin->email, 'password' => 'wrong-password'])->assertOk()->assertSee('Not allowed.');
        $this->post($path, ['email' => $operator->email, 'password' => 'Operator-secret-123'])->assertOk()->assertSee('Not allowed.');
        self::assertSame([self::OFFICE], IpAccessPolicy::current()->addresses);

        // The super admin: this network is allowed for good, with a note of who added it, and the page moves on to the sign-in page.
        $this->post($path, ['email' => $admin->email, 'password' => 'Portal-secret-123'])->assertOk()->assertSee('Access granted')
            ->assertSee('url=/sign-in', false);
        $policy = IpAccessPolicy::current();
        self::assertSame([self::OFFICE, self::HOME], $policy->addresses);
        self::assertStringStartsWith('Access link · Owner Admin · ', $policy->summary(self::HOME)['labels'][1]);
        self::assertSame('Office', $policy->summary(self::HOME)['labels'][0]);
        self::assertSame($revision + 2, $policy->revision);
        $this->assertDatabaseHas('identity_audit_events', ['action' => 'security.ip_allowlist.access_link_used', 'actor_id' => $admin->id]);
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();

        // Five tries per network every 15 minutes.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9']);
        foreach (range(1, 5) as $try) {
            $this->post($path, ['email' => $admin->email, 'password' => 'wrong-'.$try])->assertOk();
        }
        $this->post($path, ['email' => $admin->email, 'password' => 'Portal-secret-123'])->assertStatus(429);
        self::assertNotContains('198.51.100.9', IpAccessPolicy::current()->addresses);

        // A new link stops the old one; closing it leaves no link at all.
        $this->asMember($admin);
        $this->withServerVariables(['REMOTE_ADDR' => self::OFFICE]);
        $next = $this->postJson(self::POLICY.'/access-link')->assertOk()->json('data.access_path');
        self::assertNotSame($path, $next);
        $this->get($path)->assertNotFound();
        $this->deleteJson(self::POLICY.'/access-link')->assertOk()->assertJsonPath('data.access_path', null);
        $this->get($next)->assertNotFound();
        // Only a super admin manages the link.
        $this->asMember($operator);
        $this->postJson(self::POLICY.'/access-link')->assertForbidden();
    }
}
