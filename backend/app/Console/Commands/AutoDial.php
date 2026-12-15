<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Dialing\AutoDialer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Long-running worker: places the next call of every campaign that has a list switched on for dialing. */
final class AutoDial extends Command
{
    protected $signature = 'dialer:auto-dial {--once : run one round and stop} {--interval=1 : seconds between rounds}';
    protected $description = 'Dial the lists of active campaigns one number at a time and hand answered calls to the agents';

    public function handle(AutoDialer $dialer): int
    {
        if (! config('dialer.auto_dial.enabled')) {
            $this->warn('Auto dial is switched off (DIALER_AUTO_DIAL).');

            return self::SUCCESS;
        }
        do {
            try {
                $this->line('placed '.count($dialer->tick()));
            } catch (Throwable $failure) {
                Log::warning('auto_dial.round_failed', ['reason' => class_basename($failure)]);
            }
            if ($this->option('once')) {
                return self::SUCCESS;
            }
            sleep(max(1, (int) $this->option('interval')));
        } while (true);
    }
}
