<?php

declare(strict_types=1);

namespace App\Modules\SystemAdmin;

use App\Modules\Identity\AuditTrail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RecoverIpAccess extends Command
{
    protected $signature = 'security:allow-ip {address : Exact IPv4 or IPv6 address} {--replace= : Remove this address when replacing a full list entry}';
    protected $description = 'Restore administrator network access while preserving enforcement';

    public function handle(): int
    {
        $ip = IpAccessPolicy::normalize($this->argument('address'));
        $remove = $this->option('replace');
        $previous = $remove === null ? null : IpAccessPolicy::normalize($remove);
        if ($ip === null || ($remove !== null && $previous === null)) {
            $this->error('Supply a valid IPv4 or IPv6 address.');
            return self::INVALID;
        }
        return DB::transaction(function () use ($ip, $previous): int {
            $policy = IpAccessPolicy::current(true);
            $entries = $policy->addresses;
            if ($previous !== null && !in_array($previous, $entries, true)) {
                $this->error('The address to replace is not on the saved list.');
                return self::INVALID;
            }
            if ($previous !== null) {
                $entries = array_values(array_diff($entries, [$previous]));
            }
            if (!in_array($ip, $entries, true)) {
                if (count($entries) >= 128) {
                    $this->error('The list is full. Use --replace to name the address to remove.');
                    return self::INVALID;
                }
                $entries[] = $ip;
            }
            $policy->replace($policy->enabled, $entries, $ip);
            if ($policy->wasChanged()) {
                AuditTrail::recordFor(null, 'security.ip_allowlist.recovered', 'security', 1, (string) Str::uuid());
            }
            $this->info('Address allowed. Sign in from that network.');
            return self::SUCCESS;
        }, 3);
    }
}
