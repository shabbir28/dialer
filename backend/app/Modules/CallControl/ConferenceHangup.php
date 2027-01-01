<?php

declare(strict_types=1);

namespace App\Modules\CallControl;

use App\Modules\Provider\AsteriskManager;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Hangs up the legs that are left in a transfer conference once the customer has gone, so the person the call was
 * transferred to (and the agent, if still there) is not left on an empty call. Each leg gets a normal SIP hangup (BYE).
 * Never throws: tracking calls must go on even if the call server refuses.
 */
class ConferenceHangup
{
    private const CHANNEL = '/^PJSIP\/[A-Za-z0-9_-]+-[0-9a-f]{8}$/D';

    public function __construct(private readonly ?AsteriskManager $manager = null) {}

    /** @param list<string> $channels */
    public function channels(array $channels): void
    {
        foreach ($channels as $channel) {
            if ($this->manager === null || (preg_match(self::CHANNEL, $channel) !== 1 && preg_match(\App\Modules\Provider\AsteriskCallProvider::INGROUP_CONSULT, $channel) !== 1)) {
                continue;
            }
            try {
                $this->manager->action('Hangup', ['Channel' => $channel, 'Cause' => '16']);
            } catch (Throwable) {
                Log::warning('call_tracking.conference_hangup_failed');
            }
        }
    }
}
