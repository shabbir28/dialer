<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Carriers\TrunkAllowlist;
use Illuminate\Console\Command;

/** Writes the generated trunk files once (after the call server install, or to repair them). */
final class SyncTrunks extends Command
{
    protected $signature = 'dialer:sync-trunks';
    protected $description = 'Write the PJSIP endpoints and firewall address list of the IP allowlist trunks';

    public function handle(TrunkAllowlist $trunks): int
    {
        $trunks->sync();
        $this->info(count($trunks->trunks()).' IP allowlist trunk(s) written.');

        return self::SUCCESS;
    }
}
