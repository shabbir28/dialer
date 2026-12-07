<?php

declare(strict_types=1);

namespace App\Modules\CallControl;

use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Publishes a small call-state hint on the organization's private channel once the change is committed.
 * Payloads carry identifiers and state only, never phone numbers or notes. Without Reverb settings nothing is sent.
 */
final class CallEventBroadcaster
{
    public function __construct(private readonly BroadcastManager $broadcasts) {}

    public static function channel(int $organization): string
    {
        return 'private-organization.'.$organization.'.calls';
    }

    public function configured(): bool
    {
        $settings = config('broadcasting.connections.reverb');

        return ! empty($settings['key']) && ! empty($settings['secret']) && ! empty($settings['app_id']);
    }

    public function connection(int $organization): ?array
    {
        $settings = config('broadcasting.connections.reverb');

        return $this->configured()
            ? ['app_key' => $settings['key'], 'host' => $settings['options']['host'], 'port' => $settings['options']['port'], 'channel' => self::channel($organization)]
            : null;
    }

    /** @return array<string, mixed> */
    public function sign(int $organization, string $channel, string $socket): array
    {
        abort_unless($this->configured(), 409, 'The live stream is not configured.');
        abort_unless(hash_equals(self::channel($organization), $channel), 403);

        return json_decode($this->broadcasts->connection('reverb')->getPusher()->authorizeChannel($channel, $socket), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $payload */
    public function publish(int $organization, array $payload): void
    {
        if (! $this->configured()) {
            return;
        }
        DB::afterCommit(function () use ($organization, $payload): void {
            try {
                $this->broadcasts->connection('reverb')->broadcast([self::channel($organization)], 'call.changed', $payload + ['version' => 1]);
            } catch (Throwable) {
                Log::warning('call_control.stream_unavailable');
            }
        });
    }
}
