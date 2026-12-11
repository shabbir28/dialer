<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Identity\Totp;
use PHPUnit\Framework\TestCase;

final class TotpTest extends TestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; // RFC 6238 test key "12345678901234567890"

    public function test_matches_the_rfc_6238_vector(): void
    {
        self::assertSame('287082', Totp::code(self::SECRET, intdiv(59, 30)));
        self::assertSame('081804', Totp::code(self::SECRET, intdiv(1111111109, 30)));
    }

    public function test_accepts_one_step_of_drift_and_refuses_replay_and_junk(): void
    {
        $step = Totp::verify(self::SECRET, '287082', 59 + 30);
        self::assertSame(1, $step);
        self::assertNull(Totp::verify(self::SECRET, '287082', 59, 1));
        self::assertNull(Totp::verify(self::SECRET, '287082', 59 + 90));
        self::assertNull(Totp::verify(self::SECRET, 'abcdef', 59));
    }

    public function test_base32_round_trip(): void
    {
        $bytes = random_bytes(20);
        self::assertSame($bytes, Totp::decode(Totp::encode($bytes)));
    }
}
