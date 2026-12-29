<?php

declare(strict_types=1);

namespace App\Modules\Amd;

/** The two things the setup screen asks of the AMDY.IO service. Tests replace it; nothing else talks to AMDY. */
interface AmdyGateway
{
    /** Register this server's public IP with the account (POST /api/v1/ips/register). Status 0 means AMDY could not be reached. */
    public function registerIp(): AmdyReply;

    /** Open the detection stream, send one second of silence and read the classification back. */
    public function detect(): AmdyReply;
}
