<?php

declare(strict_types=1);

namespace App\Modules\Voice;

/** What a call may reach: the voice route of a dialed number, and the extensions and queue of its workspace. */
interface VoiceCatalog
{
    public function route(string $dialed): ?VoiceRoute;

    public function extensionExists(int $organization, string $number): bool;

    /** The call server queue for a workspace's queue name, or null when the name is not one of its queues. */
    public function queue(int $organization, string $name): ?string;
}
