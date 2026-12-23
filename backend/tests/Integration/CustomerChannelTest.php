<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Agents\SoftphoneCallLookup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CustomerChannelTest extends WorkspaceTestCase
{
    /** @return array{0: int, 1: string} the call and the name of its carrier leg */
    private function seedCall(int $org, string $direction, ?string $carrierAnswered): array
    {
        $id = (int) DB::table('call_records')->insertGetId(['organization_id' => $org, 'direction' => $direction, 'state' => 'active', 'customer_number' => '1209'.random_int(1000000, 9999999),
            'started_at' => now(), 'last_event_at' => now(), 'correlation_id' => 'c-'.Str::random(10), 'leg_count' => 2, 'has_gaps' => false]);
        $carrier = 'PJSIP/trk-66-135-28-68-'.dechex(random_int(0x10000000, 0xffffffff));
        DB::table('call_legs')->insert(['call_id' => $id, 'leg_ref' => $carrier, 'state' => 'active', 'started_at' => now(), 'answered_at' => $carrierAnswered]);
        DB::table('call_legs')->insert(['call_id' => $id, 'leg_ref' => 'PJSIP/1014-'.dechex(random_int(0x10000000, 0xffffffff)), 'state' => 'active', 'started_at' => now(), 'answered_at' => now()]);

        return [$id, $carrier];
    }

    public function test_an_inbound_calls_carrier_leg_is_the_customer_even_when_the_trunk_never_reported_it_answered(): void
    {
        [, $org] = $this->member();
        $lookup = new SoftphoneCallLookup();

        // Inbound, carrier leg never marked answered: still the customer, so a transfer can be dispatched.
        [$call, $carrier] = $this->seedCall($org->id, 'inbound', null);
        self::assertSame($carrier, $lookup->customerChannel($call));
        // Outbound: the customer is only the carrier leg once answered.
        [$call] = $this->seedCall($org->id, 'outbound', null);
        self::assertNull($lookup->customerChannel($call));
        [$call, $carrier] = $this->seedCall($org->id, 'outbound', (string) now());
        self::assertSame($carrier, $lookup->customerChannel($call));
    }
}
