<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use App\Modules\Organizations\Organization;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

abstract class WorkspaceTestCase extends TestCase
{
    use DatabaseTransactions;

    protected function member(string $role = 'owner', string $platformRole = 'admin'): array
    {
        self::assertSame('testing', app()->environment());
        self::assertSame('dialer_test', DB::connection()->getDatabaseName());
        $user = User::create([
            'email' => Str::uuid().'@example.test', 'name' => 'Synthetic tester',
            'password' => Str::random(36), 'platform_role' => $platformRole,
        ])->refresh();
        $organization = new Organization();
        $organization->name = 'Local test organization';
        $organization->save();
        DB::table('organization_memberships')->insert([
            'organization_id' => $organization->id, 'user_id' => $user->id, 'role' => $role,
        ]);
        return [$user, $organization];
    }

    protected function asMember(User $user): void
    {
        app('auth')->forgetGuards();
        $this->actingAs($user, 'web')->withSession([
            'identity.version' => $user->session_version,
            'identity.expires_at' => now()->addMinutes(10)->timestamp,
        ]);
    }
}
