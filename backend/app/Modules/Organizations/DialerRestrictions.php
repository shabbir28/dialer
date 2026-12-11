<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

final class DialerRestrictions
{
    public const KEYS = ['manual_dial', 'inbound_calls', 'transfer', 'hangup', 'pause', 'callback_disposition', 'call_history', 'threeway', 'record'];
}
