<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\CallTimes\CallTimeSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class CallTimesTest extends WorkspaceTestCase
{
    private int $org;

    private function boot(): void
    {
        [$admin, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($admin);
    }

    private function url(string $path, string $tail = ''): string
    {
        return '/api/v1/organizations/'.$this->org.'/'.$path.$tail;
    }

    private function time(array $more = []): array
    {
        return ['code' => 'OFFICE', 'name' => 'Office hours', 'default_start' => 900, 'default_stop' => 1700, ...$more];
    }

    public function test_call_times_state_call_times_and_holidays_are_created_changed_and_deleted(): void
    {
        $this->boot();
        $this->postJson($this->url('call-times'), $this->time(['days' => ['sunday' => ['start' => 0, 'stop' => 0], 'saturday' => ['start' => 1000, 'stop' => 1400]]]))->assertCreated()
            ->assertJsonPath('data.days.saturday.start', 1000)->assertJsonPath('data.revision', 1);
        $this->postJson($this->url('call-times'), $this->time())->assertStatus(422);
        $this->postJson($this->url('call-times'), $this->time(['code' => 'NONE']))->assertStatus(422);
        $this->postJson($this->url('call-times'), $this->time(['code' => 'BAD1', 'default_start' => 1800, 'default_stop' => 900]))->assertStatus(422);
        $this->postJson($this->url('call-times'), $this->time(['code' => 'BAD2', 'default_stop' => 2500]))->assertStatus(422);
        $this->postJson($this->url('call-times'), $this->time(['code' => 'BAD3', 'days' => ['monday' => ['start' => 1700, 'stop' => 900]]]))->assertStatus(422);
        $this->postJson($this->url('call-times'), $this->time(['code' => 'BAD4', 'state_rules' => ['nope']]))->assertStatus(422);

        $this->postJson($this->url('state-call-times'), ['code' => 'florida', 'state' => 'fl', 'name' => 'Florida', 'default_start' => 800, 'default_stop' => 2000])->assertCreated()->assertJsonPath('data.state', 'FL');
        $this->postJson($this->url('state-call-times'), ['code' => 'nostate', 'name' => 'No state', 'default_start' => 800, 'default_stop' => 2000])->assertStatus(422);
        $this->postJson($this->url('call-time-holidays'), ['code' => 'XMAS', 'name' => 'Christmas', 'holiday_date' => '2026-12-25', 'status' => 'ACTIVE', 'start_time' => 0, 'stop_time' => 0])->assertCreated();
        $this->postJson($this->url('call-time-holidays'), ['code' => 'BADD', 'name' => 'Bad', 'holiday_date' => '25/12/2026', 'status' => 'ACTIVE', 'start_time' => 0, 'stop_time' => 0])->assertStatus(422);

        $edit = fn (array $more) => array_diff_key($this->time($more), ['code' => 1]);
        $this->putJson($this->url('call-times', '/OFFICE'), $edit(['state_rules' => ['florida'], 'holiday_rules' => ['XMAS'], 'expected_revision' => 1]))->assertOk()
            ->assertJsonPath('data.state_rules.0', 'florida')->assertJsonPath('data.revision', 2);
        $this->putJson($this->url('call-times', '/OFFICE'), $edit(['expected_revision' => 1]))->assertStatus(409);
        $this->deleteJson($this->url('state-call-times', '/florida'))->assertStatus(422);
        $this->deleteJson($this->url('call-time-holidays', '/XMAS'))->assertStatus(422);
        $this->deleteJson($this->url('call-times', '/OFFICE'))->assertOk();
        $this->deleteJson($this->url('state-call-times', '/florida'))->assertOk();
        $this->deleteJson($this->url('call-time-holidays', '/XMAS'))->assertOk();
    }

    public function test_the_six_default_call_times_are_added_once(): void
    {
        $this->boot();
        $this->postJson($this->url('call-times', '/defaults'))->assertOk()->assertJsonPath('data.added', 6);
        $this->postJson($this->url('call-times', '/defaults'))->assertOk()->assertJsonPath('data.added', 0);
        $this->assertCount(6, $this->getJson($this->url('call-times'))->json('data'));
        $this->assertSame(900, $this->getJson($this->url('call-times', '/9am-9pm'))->json('data.default_start'));
    }

    public function test_calling_is_judged_in_the_leads_own_time_with_state_rules_weekdays_and_holidays(): void
    {
        $this->boot();
        $this->postJson($this->url('state-call-times'), ['code' => 'florida', 'state' => 'FL', 'name' => 'Florida', 'default_start' => 1000, 'default_stop' => 1200])->assertCreated();
        $this->postJson($this->url('call-time-holidays'), ['code' => 'XMAS', 'name' => 'Christmas', 'holiday_date' => '2026-12-25', 'status' => 'ACTIVE', 'start_time' => 1300, 'stop_time' => 1400])->assertCreated();
        $this->postJson($this->url('call-time-holidays'), ['code' => 'OLD', 'name' => 'Old', 'holiday_date' => '2026-12-26', 'status' => 'INACTIVE', 'start_time' => 0, 'stop_time' => 0])->assertCreated();
        $this->postJson($this->url('call-times'), $this->time(['state_rules' => ['florida'], 'holiday_rules' => ['XMAS', 'OLD'],
            'days' => ['saturday' => ['start' => 1000, 'stop' => 1100], 'sunday' => ['start' => 0, 'stop' => 0]]]))->assertCreated();
        $schedule = new CallTimeSchedule();
        $at = fn (string $utc, ?string $state) => $schedule->open($this->org, 'OFFICE', $state, CarbonImmutable::parse($utc, 'UTC'), 'UTC');

        // Monday 14 Dec 2026: Texas (Central, UTC-6) 15:00 UTC is 09:00 local, inside 09:00-17:00; 14:59 UTC is 08:59, outside.
        $this->assertTrue($at('2026-12-14 15:00', 'TX'));
        $this->assertFalse($at('2026-12-14 14:59', 'TX'));
        $this->assertFalse($at('2026-12-14 23:00', 'TX'), '17:00 local is the stop');
        // California is UTC-8 in December: 17:00 UTC is 09:00 there, 16:59 is not yet.
        $this->assertTrue($at('2026-12-14 17:00', 'CA'));
        $this->assertFalse($at('2026-12-14 16:59', 'CA'));
        // A lead without a state follows the workspace zone (UTC here).
        $this->assertTrue($at('2026-12-14 09:30', null));
        $this->assertFalse($at('2026-12-14 08:30', null));
        // Florida's state call time replaces the window for Florida leads only: 10:00-12:00 Eastern (15:00-17:00 UTC).
        $this->assertTrue($at('2026-12-14 15:30', 'FL'));
        $this->assertFalse($at('2026-12-14 18:00', 'FL'), '13:00 Eastern is outside the Florida window');
        $this->assertTrue($at('2026-12-14 18:00', 'TX'), 'while a Texas lead at 12:00 is inside the office window');
        // Saturday has its own window (10:00-11:00); Sunday 0/0 falls back to the default.
        $this->assertTrue($at('2026-12-19 10:30', null));
        $this->assertFalse($at('2026-12-19 12:00', null));
        $this->assertTrue($at('2026-12-20 12:00', null));
        // An active holiday replaces the window on its date (13:00-14:00); an inactive one does nothing.
        $this->assertTrue($at('2026-12-25 13:30', null));
        $this->assertFalse($at('2026-12-25 10:00', null));
        $this->assertFalse($at('2026-12-26 12:00', null), 'Saturday 26 Dec is outside the Saturday window; the inactive holiday changes nothing');
        // A call time that does not exist, or NONE, never restricts.
        $this->assertTrue($schedule->open($this->org, 'GONE', 'TX', CarbonImmutable::parse('2026-12-14 03:00', 'UTC'), 'UTC'));
        $this->assertTrue($schedule->open($this->org, 'NONE', 'TX', CarbonImmutable::parse('2026-12-14 03:00', 'UTC'), 'UTC'));
    }
}
