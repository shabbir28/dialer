<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Callbacks\DefaultDispositions;
use Illuminate\Console\Command;

/** Adds the standard outcomes (Not Interested, Transferred, Callback, Customer Hangup, Answering Machine) that a workspace lacks. Never edits an existing one. */
final class AddDefaultDispositions extends Command
{
    protected $signature = 'dialer:add-default-dispositions {organization : The organization id}';
    protected $description = 'Add the standard dispositions a workspace does not have yet, leaving existing ones untouched';

    public function handle(): int
    {
        $added = DefaultDispositions::ensure((int) $this->argument('organization'));
        $this->info($added === [] ? 'Nothing to add: every standard disposition already exists.' : 'Added: '.implode(', ', $added).'.');

        return self::SUCCESS;
    }
}
