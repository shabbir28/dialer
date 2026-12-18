<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Carriers\TrunkAllowlist;
use App\Modules\Organizations\Organization;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class TrunkAllowlistTest extends TestCase
{
    use DatabaseTransactions;

    private function trunk(Organization $org, string $host, array $extra = [], ?string $archived = null): void
    {
        $code = 'T'.Str::random(6);
        DB::table('carrier_assets')->insert(['organization_id' => $org->id, 'code' => $code, 'kind' => 'carrier', 'name' => 'Trunk '.$host, 'archived_at' => $archived]);
        ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'sip-profiles', 'name' => 'Trunk '.$host, 'version' => 1,
            'fields' => $extra + ['asset_code' => $code, 'host' => $host, 'port' => 5060, 'auth' => 'IP allowlist', 'status' => 'ready']]);
    }

    public function test_only_ready_public_ip_allowlist_trunks_are_written_for_the_call_server(): void
    {
        $org = Organization::create(['name' => (string) Str::uuid()]);
        $this->trunk($org, '157.180.56.218');
        $this->trunk($org, '157.180.56.219', ['port' => 5070]);
        $this->trunk($org, '108.61.203.154');                          // reserved: has a hand-made endpoint
        $this->trunk($org, '10.0.0.5');                                // private
        $this->trunk($org, 'sip.example.test');                        // hostname
        $this->trunk($org, '157.180.56.220', ['auth' => 'Digest registration']);
        $this->trunk($org, '157.180.56.221', ['status' => 'offline']);
        $this->trunk($org, '157.180.56.222', [], now()->toDateTimeString());
        $pjsip = tempnam(sys_get_temp_dir(), 'pj');
        $allow = tempnam(sys_get_temp_dir(), 'al');
        (new TrunkAllowlist($pjsip, $allow, ['108.61.203.154']))->sync();

        $list = file_get_contents($allow);
        self::assertStringContainsString("157.180.56.218 5060\n", $list);
        self::assertStringContainsString("157.180.56.219 5070\n", $list);
        foreach (['108.61.203.154', '10.0.0.5', 'sip.example', '157.180.56.220', '157.180.56.221', '157.180.56.222'] as $absent) {
            self::assertStringNotContainsString($absent, $list);
        }
        $config = file_get_contents($pjsip);
        self::assertStringContainsString("[trk-157-180-56-218]\ntype=identify\nendpoint=trk-157-180-56-218\nmatch=157.180.56.218\n", $config);
        self::assertStringContainsString('contact=sip:157.180.56.219:5070', $config);
        self::assertStringNotContainsString('10.0.0.5', $config);
        unlink($pjsip);
        unlink($allow);
    }

    public function test_nothing_is_written_when_the_files_are_not_configured(): void
    {
        (new TrunkAllowlist('', ''))->sync();
        self::assertTrue(TrunkAllowlist::publicIpv4('157.180.56.218'));
        self::assertFalse(TrunkAllowlist::publicIpv4('192.168.1.1'));
        self::assertFalse(TrunkAllowlist::publicIpv4('127.0.0.1'));
        self::assertFalse(TrunkAllowlist::publicIpv4('157.180.56.218; rm'));
        self::assertFalse(TrunkAllowlist::publicIpv4('999.1.1.1'));
    }

    public function test_a_registered_voice_bot_is_let_in_from_its_own_public_ipv4_address_only(): void
    {
        $org = Organization::create(['name' => (string) Str::uuid()]);
        foreach ([['Bot A', '65.108.15.117'], ['Bot B', '10.0.0.0/8'], ['Bot C', '10.1.2.3'], ['Bot D', '2001:db8::1']] as [$name, $ip]) {
            DB::table('voice_bots')->insert(['organization_id' => $org->id, 'name' => $name, 'ip' => $ip, 'active' => false, 'created_at' => now(), 'updated_at' => now()]);
        }
        $pjsip = tempnam(sys_get_temp_dir(), 'pj');
        $allow = tempnam(sys_get_temp_dir(), 'al');
        (new TrunkAllowlist($pjsip, $allow, []))->sync();

        self::assertStringContainsString("65.108.15.117 5060\n", file_get_contents($allow));
        foreach (['10.', '2001'] as $absent) {
            self::assertStringNotContainsString($absent, file_get_contents($allow));
        }
        self::assertStringContainsString("[trk-65-108-15-117]\ntype=identify\nendpoint=trk-65-108-15-117\nmatch=65.108.15.117\n", file_get_contents($pjsip));
    }
}
