<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Carriers\SipOptionsProbe;
use App\Modules\Workspace\ConfigurationRecord;

final class TrunkHealthTest extends WorkspaceTestCase
{
    public function test_trunk_latency_and_call_errors_are_listed_read_only_and_scoped_to_members(): void
    {
        [$user, $org] = $this->member('owner', 'admin');
        [$outsider] = $this->member();
        foreach ([['Main trunk', 'TRNK1', '203.0.113.9'], ['Silent trunk', 'TRNK2', '203.0.113.10']] as [$name, $code, $host]) {
            ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'sip-profiles', 'name' => $name, 'version' => 1,
                'fields' => ['asset_code' => $code, 'host' => $host, 'port' => 5060, 'transport' => 'UDP', 'status' => 'Active']]);
        }
        $this->app->instance(SipOptionsProbe::class, new class extends SipOptionsProbe {
            public function milliseconds(string $host, int $port): ?int
            {
                return $host === '203.0.113.9' ? 37 : null;
            }
        });
        $csv = tempnam(sys_get_temp_dir(), 'cdr');
        $row = static fn (string $src, string $dst, string $context, string $channel, string $destChannel, string $start, int $seconds, string $result): string =>
            '"","'.$src.'","'.$dst.'","'.$context.'","","'.$channel.'","'.$destChannel.'","Dial","","'.$start.'","","'.$start.'",'.$seconds.',0,"'.$result.'","DOCUMENTATION","1.1",""'."\n";
        file_put_contents($csv, $row('1002', '12025550123', 'dialer-out', 'PJSIP/1002-00000001', 'PJSIP/carrier-00000002', '2026-12-14 10:00:00', 12, 'NO ANSWER')
            .$row('1002', '12025550124', 'dialer-out', 'PJSIP/1002-00000003', 'PJSIP/carrier-00000004', '2026-12-14 10:05:00', 20, 'ANSWERED')
            .$row('19995550100', '9303003466', 'from-trunk', 'PJSIP/carrier-00000005', 'PJSIP/1002-00000006', '2026-12-14 10:10:00', 3, 'BUSY')
            .$row('1001', '1002', 'internal', 'PJSIP/1001-00000007', 'PJSIP/1002-00000008', '2026-12-14 10:15:00', 1, 'BUSY'));
        config(['dialer.asterisk.cdr_file' => $csv]);

        $this->asMember($user);
        $url = '/api/v1/organizations/'.$org->id.'/carrier-assets/health';
        $data = $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('data');
        self::assertSame([37, null], array_column($data['trunks'], 'latency_ms'));
        self::assertSame([true, false], array_column($data['trunks'], 'reachable'));
        self::assertSame(['busy', 'no answer'], array_column($data['errors'], 'result'), 'newest first; answered and extension-to-extension calls are not trunk errors');
        self::assertSame(['inbound', 'outbound'], array_column($data['errors'], 'direction'));
        self::assertSame('carrier', $data['errors'][0]['trunk']);
        self::assertStringNotContainsString('12025550123', json_encode($data), 'numbers are masked');

        config(['dialer.asterisk.cdr_file' => '']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.errors', []);
        unlink($csv);

        $this->asMember($outsider);
        $this->getJson($url)->assertNotFound();
    }

    public function test_the_live_trunk_ping_lists_every_trunk_and_never_probes_a_private_address(): void
    {
        [$user, $org] = $this->member('owner', 'admin');
        [$outsider] = $this->member();
        foreach ([['Private trunk', 'TRNK1', '10.0.0.5'], ['Named trunk', 'TRNK2', 'sip.carrier.example']] as [$name, $code, $host]) {
            ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'sip-profiles', 'name' => $name, 'version' => 1,
                'fields' => ['asset_code' => $code, 'host' => $host, 'port' => 5060, 'transport' => 'UDP', 'status' => 'Active']]);
        }
        $this->asMember($user);
        $url = '/api/v1/organizations/'.$org->id.'/carrier-assets/ping';
        $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(2, 'data.pings')
            ->assertJsonPath('data.pings.0.status', 'unsupported')->assertJsonPath('data.pings.1.status', 'unsupported')->assertJsonPath('data.pings.0.ms', null);
        $this->asMember($outsider);
        $this->getJson($url)->assertNotFound();
    }

    public function test_extension_presence_is_offline_until_the_owner_is_signed_in_and_hidden_from_outsiders(): void
    {
        [$user, $org] = $this->member('owner', 'admin');
        [$outsider] = $this->member();
        foreach (['1001', '1002'] as $number) {
            ConfigurationRecord::forceCreate(['organization_id' => $org->id, 'kind' => 'extension-profiles', 'name' => 'Line '.$number, 'version' => 1,
                'fields' => ['number' => $number, 'status' => 'Active', 'softphone' => 'Yes', 'asset_code' => 'EXT-'.$number, 'assigned_user_id' => $number === '1001' ? $user->id : null]]);
        }
        $this->asMember($user);
        $url = '/api/v1/organizations/'.$org->id.'/carrier-assets/extension-presence';
        $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.extensions.1001', 'offline')->assertJsonPath('data.extensions.1002', 'offline');
        \Illuminate\Support\Facades\DB::table('sessions')->insert(['id' => 'presence-test', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.extensions.1001', 'available')->assertJsonPath('data.extensions.1002', 'offline');
        $this->asMember($outsider);
        $this->getJson($url)->assertNotFound();
    }
}
