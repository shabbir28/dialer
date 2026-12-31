<?php

declare(strict_types=1);

namespace App\Modules\SystemAdmin;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class IpAccessPolicy extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'addresses' => 'array', 'labels' => 'array', 'revision' => 'integer'];
    }

    public static function current(bool $lock = false): self
    {
        $policy = self::query()->when($lock, fn ($query) => $query->lockForUpdate())->find(1);
        abort_unless($policy, 503);

        return $policy;
    }

    public static function normalize(string $address): ?string
    {
        if (!filter_var($address, FILTER_VALIDATE_IP)) {
            return null;
        }
        $bytes = inet_pton($address);
        // A dual-stack listener can represent the same IPv4 peer as ::ffff:a.b.c.d.
        if (strlen($bytes) === 16 && str_starts_with($bytes, str_repeat("\0", 10)."\xff\xff")) {
            $bytes = substr($bytes, 12);
        }

        return inet_ntop($bytes);
    }

    public static function peer(Request $request): ?string
    {
        // REMOTE_ADDR comes from the socket or the explicitly trusted ingress.
        return self::normalize((string) $request->server('REMOTE_ADDR'));
    }

    public function permits(?string $peer): bool
    {
        return !$this->enabled || ($peer !== null && in_array($peer, $this->addresses, true));
    }

    /**
     * @param list<string> $addresses
     * @param list<string|null>|null $labels a note for each address, in the same order; null keeps the notes of the addresses that stay
     */
    public function replace(bool $enabled, array $addresses, string $currentIp, ?array $labels = null): void
    {
        $normalized = array_map(self::normalize(...), $addresses);
        if (in_array(null, $normalized, true) || count($normalized) !== count(array_unique($normalized)) || count($normalized) > 128) {
            throw ValidationException::withMessages(['addresses' => ['Enter up to 128 distinct IPv4 or IPv6 addresses.']]);
        }
        if ($labels !== null && count($labels) !== count($normalized)) {
            throw ValidationException::withMessages(['labels' => ['Give one description for each address (it may be empty).']]);
        }
        $old = (array) ($this->labels ?? []);
        $notes = [];
        foreach ($normalized as $i => $ip) {
            $note = trim((string) ($labels === null ? ($old[$ip] ?? '') : ($labels[$i] ?? '')));
            if ($note !== '') {
                $notes[$ip] = $note;
            }
        }
        $this->labels = $notes;
        if ($enabled && !in_array($currentIp, $normalized, true)) {
            throw ValidationException::withMessages(['addresses' => ['Add your current IP before enforcing this list.']]);
        }
        $this->enabled = $enabled;
        $this->addresses = $normalized;
        if ($this->isDirty()) {
            $this->revision++;
            $this->save();
        }
    }

    public function summary(string $peer): array
    {
        $notes = (array) ($this->labels ?? []);

        return ['enabled' => $this->enabled, 'addresses' => $this->addresses,
            'labels' => array_map(fn (string $ip): string => (string) ($notes[$ip] ?? ''), $this->addresses),
            'revision' => $this->revision, 'current_ip' => $peer,
            'access_path' => $this->portal_token === null ? null : '/access/'.$this->portal_token];
    }

    /** Whether a token is the access link's secret (compared in constant time). */
    public function portalAccepts(string $token): bool
    {
        return is_string($this->portal_token) && $this->portal_token !== '' && hash_equals($this->portal_token, $token);
    }

    /**
     * Adds a network from the access link, for good, with a note of who added it and when. Returns false when the list is full.
     */
    public function allowFromPortal(string $ip, string $note): bool
    {
        if (in_array($ip, $this->addresses, true)) {
            return true;
        }
        if (count($this->addresses) >= 128) {
            return false;
        }
        $notes = (array) ($this->labels ?? []);
        $addresses = [...$this->addresses, $ip];
        $this->replace($this->enabled, $addresses, $ip, array_map(fn (string $a): string => $a === $ip ? $note : (string) ($notes[$a] ?? ''), $addresses));

        return true;
    }
}
