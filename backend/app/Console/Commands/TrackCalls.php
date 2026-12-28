<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\CallControl\LiveCallTracker;
use App\Modules\Provider\AsteriskEventStream;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Long-running listener: follows real calls on the local call server and records their state. */
final class TrackCalls extends Command
{
    protected $signature = 'dialer:track-calls';
    protected $description = 'Follow call events from the local call server and keep Live Calls up to date';

    public function handle(LiveCallTracker $tracker): int
    {
        if (config('dialer.call_provider') !== 'asterisk') {
            $this->warn('The call provider is not asterisk: nothing to track.');

            return self::SUCCESS;
        }
        $ami = config('dialer.asterisk');
        $stream = new AsteriskEventStream($ami['host'], $ami['port'], $ami['username'], $ami['secret']);
        $lastSweep = 0;
        $lastDeadAir = 0;
        while (true) {
            try {
                $tracker->closeStale();
                foreach ($stream->events() as $event) {
                    if ($event !== null) {
                        $tracker->handle($event);
                    }
                    if (time() - $lastDeadAir >= 1) {
                        $tracker->deadAirSweep();
                        $lastDeadAir = time();
                    }
                    if (time() - $lastSweep > 60) {
                        $tracker->closeStale();
                        $lastSweep = time();
                    }
                }
            } catch (Throwable $failure) {
                Log::warning('call_tracking.disconnected', ['reason' => class_basename($failure)]);
                sleep(3);
            }
        }
    }
}
