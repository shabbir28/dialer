<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Recordings\QaScore;
use PHPUnit\Framework\TestCase;

final class QaScoreTest extends TestCase
{
    public function test_equal_weights_by_default(): void
    {
        $result = QaScore::evaluate(['a', 'b'], null, null, ['a' => 5, 'b' => 0]);
        $this->assertSame(50.0, $result['weighted_score']);
        $this->assertFalse($result['critical_failed']);
    }

    public function test_weights_apply(): void
    {
        $result = QaScore::evaluate(['a', 'b'], ['a' => 25, 'b' => 75], null, ['a' => 5, 'b' => 4]);
        $this->assertSame(85.0, $result['weighted_score']);
    }

    public function test_a_high_score_does_not_hide_a_critical_failure(): void
    {
        $result = QaScore::evaluate(['a', 'b'], ['a' => 10, 'b' => 90], ['a'], ['a' => 0, 'b' => 5]);
        $this->assertSame(90.0, $result['weighted_score']);
        $this->assertTrue($result['critical_failed']);
        $this->assertSame(['a'], $result['critical_failures']);
    }
}
