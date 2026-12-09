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
        return ['enabled' => 'boolean', 'addresses' => 'array', 'revision' => 'integer'];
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

    public function replace(bool $enabled, array $addresses, string $currentIp): void
    {
        $normalized = array_map(self::normalize(...), $addresses);
        if (in_array(null, $normalized, true) || count($normalized) !== count(array_unique($normalized)) || count($normalized) > 128) {
            throw ValidationException::withMessages(['addresses' => ['Enter up to 128 distinct IPv4 or IPv6 addresses.']]);
        }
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
        return ['enabled' => $this->enabled, 'addresses' => $this->addresses, 'revision' => $this->revision, 'current_ip' => $peer];
    }
}
