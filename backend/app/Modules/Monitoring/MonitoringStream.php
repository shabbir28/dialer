<?php

declare(strict_types=1);

namespace App\Modules\Monitoring;

use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class MonitoringStream
{
    public function __construct(private readonly BroadcastManager $broadcasts, private readonly MonitoringRecipients $recipients) {}

    public function channel(int $organization, string $session): string
    {
        return 'monitoring.'.$organization.'.'.hash_hmac('sha256', $session, config('app.key'));
    }

    public function connection(int $organization, Request $request): ?array
    {
        $settings = config('broadcasting.connections.reverb');
        if (empty($settings['key']) || empty($settings['secret']) || empty($settings['app_id'])) {
            return null;
        }

        return ['app_key' => $settings['key'], 'port' => $settings['options']['port'],
            'channel' => $this->channel($organization, $request->session()->getId())];
    }

    public function sign(string $channel, string $socket): array
    {
        $driver = $this->broadcasts->connection('reverb');

        return json_decode($driver->getPusher()->authorizeChannel($channel, $socket), true, flags: JSON_THROW_ON_ERROR);
    }

    /** The socket carries a refresh hint. Protected observations are fetched with a new scope check. */
    public function changed(int $organization): void
    {
        if (!config('broadcasting.connections.reverb.secret')) {
            return;
        }
        DB::afterCommit(function () use ($organization): void {
            try {
                $channels = [];
                foreach ($this->recipients->sessionIds($organization) as $id) {
                    $channels[] = 'private-'.$this->channel($organization, $id);
                    if (count($channels) === 100) {
                        $this->broadcasts->connection('reverb')->broadcast($channels, 'monitoring.changed', ['version' => 1]);
                        $channels = [];
                    }
                }
                if ($channels !== []) {
                    $this->broadcasts->connection('reverb')->broadcast($channels, 'monitoring.changed', ['version' => 1]);
                }
            } catch (Throwable) {
                Log::warning('monitoring.stream_unavailable');
            }
        });
    }
}
