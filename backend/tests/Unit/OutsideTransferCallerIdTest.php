<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Agents\OutsideTransfer;
use Tests\TestCase;

final class OutsideTransferCallerIdTest extends TestCase
{
    public function test_the_outside_person_sees_the_customers_number_instead_of_the_agents(): void
    {
        $outside = ['destination' => '17609579605', 'caller_id' => '9895753187'];
        self::assertSame(['caller_id' => '2092592594', 'destination' => '17609579605'], OutsideTransfer::showingCustomer($outside, '12092592594'));
        self::assertSame('2092592594', OutsideTransfer::showingCustomer($outside, '+1 (209) 259-2594')['caller_id']);
        self::assertSame('442529366012', OutsideTransfer::showingCustomer($outside, '442529366012')['caller_id']);
    }

    public function test_an_unknown_customer_number_or_the_switch_off_keeps_the_agents_number(): void
    {
        $outside = ['destination' => '17609579605', 'caller_id' => '9895753187'];
        self::assertSame($outside, OutsideTransfer::showingCustomer($outside, null));
        self::assertSame($outside, OutsideTransfer::showingCustomer($outside, '12345'));
        config(['dialer.transfer_shows_customer' => false]);
        self::assertSame($outside, OutsideTransfer::showingCustomer($outside, '12092592594'));
    }
}
