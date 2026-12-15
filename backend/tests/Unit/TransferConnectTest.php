<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Agents\TransferConnect;
use PHPUnit\Framework\TestCase;

final class TransferConnectTest extends TestCase
{
    public function test_ids_and_overrides_are_parsed_strictly(): void
    {
        $this->assertSame([1, 22, 3], TransferConnect::ids('1, 22;3,1 x'));
        $this->assertSame([], TransferConnect::ids(''));
        $this->assertSame([5 => 'DIRECT', 7 => 'RINGING'], TransferConnect::overrides('5=direct, 7 = RINGING, 9=MAYBE, x=DIRECT'));
    }
}
