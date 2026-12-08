<?php

declare(strict_types=1);

namespace App\Modules\Voice;

/** One call's conversation with the call server over the Asterisk Gateway Interface. */
interface AgiChannel
{
    /** @return array<string, string> The agi_* variables the call server sent, without the prefix. */
    public function variables(): array;

    /** @throws ChannelGone when the caller has hung up */
    public function send(string $command): AgiReply;
}
