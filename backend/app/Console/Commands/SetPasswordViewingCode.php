<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Identity\PasswordViewingCode;
use Illuminate\Console\Command;

/** Sets the code that unblurs the Password column of the Users table. The code is read from standard input and only its hash is stored. */
final class SetPasswordViewingCode extends Command
{
    protected $signature = 'dialer:set-password-viewing-code';
    protected $description = 'Set the code a Super Admin types to unblur every password in the Users table (read from standard input)';

    public function handle(): int
    {
        $code = trim((string) stream_get_contents(STDIN));
        if (strlen($code) < 8 || strlen($code) > 72) {
            $this->error('The code must be 8 to 72 characters (send it on standard input).');

            return self::FAILURE;
        }
        PasswordViewingCode::set($code);
        $this->info('Password viewing code saved.');

        return self::SUCCESS;
    }
}
