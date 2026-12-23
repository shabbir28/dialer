<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Carriers\CallFailure;
use PHPUnit\Framework\TestCase;

final class CallFailureTest extends TestCase
{
    /** A trunk leg that started at 10:00:00 and ended $seconds later, with the given call server details. */
    private function leg(int $seconds, array $details = []): object
    {
        return (object) ($details + ['dial_status' => null, 'hangup_cause' => null, 'hangup_cause_text' => null, 'started_at' => '2026-12-24 10:00:00+00',
            'answered_at' => null, 'ended_at' => '2026-12-24 10:00:'.str_pad((string) $seconds, 2, '0', STR_PAD_LEFT).'+00',
            'ringing_at' => null, 'progress_at' => null, 'hangup_requested_at' => null]);
    }

    public function test_each_reason_names_the_side_to_look_at(): void
    {
        $cases = [
            [$this->leg(0, ['dial_status' => 'CHANUNAVAIL', 'hangup_cause' => 0]), '12025550100', 'server', 'not sent'],
            [$this->leg(1, ['dial_status' => 'CONGESTION', 'hangup_cause' => 38]), '12025550100', 'carrier', 'carrier failure'],
            [$this->leg(1, ['hangup_cause' => 21, 'hangup_requested_at' => '2026-12-24 10:00:01+00']), '12025550100', 'carrier', 'rejected'],
            [$this->leg(1, ['hangup_cause' => 3]), '12025550100', 'carrier', 'no route'],
            [$this->leg(1, ['hangup_cause' => 1]), '12025550100', 'number', 'number not in service'],
            [$this->leg(0, ['dial_status' => 'CONGESTION']), '20292594', 'number', 'invalid number'],
            [$this->leg(25, ['dial_status' => 'NOANSWER', 'hangup_cause' => 19, 'progress_at' => '2026-12-24 10:00:02+00']), '12025550100', 'customer', 'no answer'],
            [$this->leg(9, ['hangup_cause' => 16, 'hangup_requested_at' => '2026-12-24 10:00:09+00']), '12025550100', 'carrier', 'ended by carrier'],
            // Calls from before the reasons were recorded: an early answer still shows, anything else says so.
            [$this->leg(10, ['answered_at' => '2026-12-24 10:00:02+00']), '12092592594', 'carrier', 'answered by carrier'],
            [$this->leg(21), '12092592594', 'unknown', 'not connected'],
        ];
        foreach ($cases as [$leg, $number, $side, $result]) {
            $why = CallFailure::explain($leg, null, 'outbound', $number);
            self::assertNotNull($why);
            self::assertSame([$side, $result], [$why['side'], $why['result']], $why['reason']);
            self::assertNotSame('', $why['reason']);
        }
    }

    public function test_connected_calls_are_not_errors_and_an_unanswered_inbound_call_is_the_agents(): void
    {
        self::assertNull(CallFailure::explain($this->leg(50, ['answered_at' => '2026-12-24 10:00:09+00', 'dial_status' => 'ANSWER']), null, 'outbound', '12025550100'));
        self::assertNull(CallFailure::explain($this->leg(50), (object) ['answered_at' => '2026-12-24 10:00:05+00', 'hangup_requested_at' => null], 'inbound', '12025550100'));
        $why = CallFailure::explain($this->leg(14), (object) ['answered_at' => null, 'hangup_requested_at' => null], 'inbound', '12025550100');
        self::assertSame(['agent', 'not answered'], [$why['side'], $why['result']]);
        self::assertSame('Q.850 18 · No user responding · SIP 408', CallFailure::cause(18, 'whatever'));
        self::assertSame('Q.850 99 · Odd cause', CallFailure::cause(99, 'Odd cause'));
        self::assertNull(CallFailure::cause(0, null));
    }
}
