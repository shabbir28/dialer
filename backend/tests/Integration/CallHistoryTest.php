<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Agents\SoftphoneCall;
use App\Modules\Identity\User;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CallHistoryTest extends WorkspaceTestCase
{
    private function agent($org, string $number): User
    {
        $user = User::create(['name' => 'Agent '.$number, 'email' => Str::uuid().'@example.test', 'password' => Str::random(40), 'platform_role' => 'agent'])->refresh();
        DB::table('organization_memberships')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'role' => 'viewer']);
        DB::table('carrier_assets')->insert(['organization_id' => $org->id, 'code' => 'EP'.$number, 'kind' => 'endpoint', 'name' => 'Line '.$number]);
        ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'extension-profiles', 'name' => 'Line '.$number, 'version' => 1,
            'fields' => ['assigned_user_id' => $user->id, 'softphone' => 'Yes', 'status' => 'Active', 'number' => $number, 'asset_code' => 'EP'.$number]]);

        return $user;
    }

    private function record(int $org, User $user, string $number, ?string $transferredTo = null): void
    {
        SoftphoneCall::create(['organization_id' => $org, 'user_id' => $user->id, 'client_ref' => (string) Str::uuid(), 'direction' => 'outbound',
            'number' => $number, 'extension' => null, 'outcome' => 'completed', 'duration_seconds' => 12, 'disposition' => null, 'notes' => null,
            'transferred_to' => $transferredTo, 'started_at' => now()]);
    }

    public function test_an_admin_sees_every_agent_and_an_agent_sees_own_calls_and_calls_transferred_to_them(): void
    {
        [$admin, $org] = $this->member();
        $first = $this->agent($org, '1001');
        $second = $this->agent($org, '1002');
        $third = $this->agent($org, '1003');
        $this->record($org->id, $first, '13527764021', '1002');
        $this->record($org->id, $second, '13527764022');
        $this->record($org->id, $third, '13527764023');
        [, $other] = $this->member();
        $this->record($other->id, $first, '19999999999');
        $url = "/api/v1/organizations/{$org->id}/call-history";

        $this->asMember($admin);
        $all = $this->getJson($url)->assertOk()->assertJsonCount(3, 'data')->json('data');
        self::assertEqualsCanonicalizing(['Agent 1001', 'Agent 1002', 'Agent 1003'], array_column($all, 'agent'));

        $this->asMember($second);
        $rows = $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')->json('data');
        $byNumber = array_column($rows, null, 'number');
        self::assertSame('own', $byNumber['13527764022']['relation']);
        self::assertSame('transferred_in', $byNumber['13527764021']['relation']);
        self::assertSame('Agent 1001', $byNumber['13527764021']['agent']);
        self::assertArrayNotHasKey('13527764023', $byNumber);

        $this->asMember($third);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $this->asMember($first);
        $this->getJson("/api/v1/organizations/{$other->id}/call-history")->assertNotFound();
    }
}
