<?php

declare(strict_types=1);

namespace App\Modules\Monitoring;

use App\Modules\Identity\User;
use Generator;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;

final class MonitoringRecipients
{
    /** Enumerate only active membership sessions, using the same absolute deadline and revocation generation as HTTP. */
    public function sessionIds(int $organization): Generator
    {
        $sessions = User::query()->join('organization_memberships as members', 'users.id', '=', 'members.user_id')
            ->join('organizations', 'members.organization_id', '=', 'organizations.id')->whereNull('organizations.deleted_at')
            ->join('sessions', 'users.id', '=', 'sessions.user_id')
            ->where('members.organization_id', $organization)->where('users.active', true)
            ->where('sessions.last_activity', '>', now()->subMinutes((int) config('session.lifetime'))->timestamp)
            ->select('users.*', 'sessions.id as socket_session', 'sessions.payload as encrypted_state')
            ->lazyById(100, 'sessions.id', 'socket_session');

        /** @var \Illuminate\Auth\SessionGuard $guard The "web" guard is the session guard; getName() is not on the Guard contract. */
        $guard = Auth::guard('web');
        $guardKey = $guard->getName();
        foreach ($sessions as $actor) {
            if (! $actor->hasPermission('monitoring.read', $organization)) {
                continue;
            }
            $state = $this->readState($actor->encrypted_state);
            if (($state['identity']['version'] ?? null) === $actor->session_version
                && ($state['identity']['expires_at'] ?? 0) > now()->timestamp
                && (string) ($state[$guardKey] ?? '') === (string) $actor->id) {
                yield $actor->socket_session;
            }
        }
    }

    private function readState(string $payload): array
    {
        $encrypted = base64_decode($payload, true);
        if ($encrypted === false) {
            return [];
        }

        try {
            $serialized = Crypt::decrypt($encrypted);
        } catch (DecryptException) {
            return [];
        }
        if (! is_string($serialized)) {
            return [];
        }

        $state = config('session.serialization', 'php') === 'json'
            ? json_decode($serialized, true)
            : @unserialize($serialized, ['allowed_classes' => false]);

        return is_array($state) ? $state : [];
    }
}
