<?php

declare(strict_types=1);

namespace App\Modules\SystemAdmin;

use Illuminate\Contracts\Redis\Factory;
use Illuminate\Support\Facades\Http;
use Throwable;

class ServiceProbes
{
    public function __construct(private readonly Factory $redis) {}

    public function redisAvailable(): bool
    {
        try {
            foreach (["default", "cache"] as $name) {
                $pong = $this->redis->connection($name)->ping();
                if ($pong !== true && strtoupper((string) $pong) !== "PONG") {
                    return false;
                }
            }
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function reverbAvailable(): bool
    {
        $port = (int) config("reverb.servers.reverb.port");
        if ($port < 1 || $port > 65535) {
            return false;
        }
        try {
            $response = Http::withoutRedirecting()
                ->connectTimeout(1)
                ->timeout(1)
                ->withOptions(["proxy" => ""])
                ->get("http://127.0.0.1:" . $port . "/up");
            return $response->ok() && $response->json("health") === "OK";
        } catch (Throwable) {
            return false;
        }
    }
}
