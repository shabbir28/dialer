<?php

declare(strict_types=1);

namespace App\Modules\Carriers;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The digits the carrier trunk needs before every dialed number (its tech prefix). They come from the trunk's own record in
 * the SIP Trunk Inventory (the one whose address is the carrier trunk host); without a usable value the long-standing
 * prefix is used, so a missing or mistyped field can never change how calls are dialed.
 */
final class TechPrefix
{
    public const DEFAULT = '11256';

    public static function carrier(): string
    {
        try {
            $host = (string) config('dialer.carrier_trunk_host');
            $fields = $host === '' ? null : DB::table('configuration_records')->where('kind', 'sip-profiles')->whereNull('deleted_at')
                ->where('fields->host', $host)->orderBy('id')->value('fields');
            $prefix = preg_replace('/\D/', '', (string) (json_decode((string) $fields, true)['tech_prefix'] ?? '')) ?? '';
        } catch (Throwable) {
            return self::DEFAULT;
        }

        return $prefix !== '' && strlen($prefix) <= 24 ? $prefix : self::DEFAULT;
    }
}
