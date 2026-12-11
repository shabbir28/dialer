<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\PlatformRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SoftphoneOnlyRoleTest extends WorkspaceTestCase
{
    public function test_a_custom_role_without_extra_permissions_gets_the_softphone_and_no_history_or_reports(): void
    {
        [$user, $org] = $this->member();
        $role = PlatformRole::create(['name' => 'Softphone only', 'name_key' => Str::random(12)]);
        DB::table('users')->where('id', $user->id)->update(['platform_role' => 'custom', 'platform_role_id' => $role->getKey()]);
        $this->asMember($user->refresh());
        $base = '/api/v1/organizations/'.$org->id;

        self::assertSame(['softphone.read'], $this->getJson('/api/v1/auth/me')->assertOk()->json('data.permissions'));
        $this->getJson($base.'/calls')->assertForbidden();
        $this->postJson($base.'/reports/operations', ['report' => 'call-history', 'from' => '2026-12-01', 'to' => '2026-12-02', 'timezone' => 'UTC'])->assertForbidden();
        $this->postJson($base.'/lead-search/calls', ['phone_number' => '2092592594'])->assertForbidden();
        $this->getJson($base.'/softphone/extension')->assertOk();
    }
}
