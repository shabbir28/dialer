<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

final class User extends Authenticatable
{
    use HasApiTokens;

    // Keep persisted values stable so existing accounts retain their permissions.
    public const ROLES = ['admin' => 'operator', 'super_admin' => 'admin'];

    private const STORED_ROLES = ['operator', 'admin', 'auditor'];

    private const SCOPED_DOMAINS = ['organizations', 'agents', 'compliance', 'leads', 'campaigns', 'calls', 'inbound', 'carriers',
        'routing', 'dialing', 'callbacks', 'recordings', 'monitoring', 'reports', 'provider'];

    protected $fillable = ['name', 'email', 'password', 'platform_role'];
    protected $hidden = ['password', 'session_version'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'active' => 'boolean', 'session_version' => 'integer'];
    }

    public function permissions(): array
    {
        if (! $this->active) {
            return [];
        }

        $permissions = match ($this->platform_role) {
            'admin' => ['identity.users.read', 'identity.users.manage', 'identity.sessions.revoke', 'identity.audit.read', 'organizations.create'],
            'auditor' => ['identity.audit.read'],
            default => [],
        };
        if (in_array($this->platform_role, self::STORED_ROLES, true)) {
            foreach (self::SCOPED_DOMAINS as $domain) {
                $permissions[] = $domain.'.read';
                if ($this->platform_role !== 'auditor') {
                    $permissions[] = $domain.'.manage';
                }
            }
        }
        if ($this->platform_role === 'admin') {
            array_push($permissions, 'system.read', 'system.manage', 'billing.read', 'billing.manage', 'integrations.read', 'integrations.manage');
        } elseif ($this->platform_role === 'auditor') {
            array_push($permissions, 'billing.read', 'integrations.read');
        }

        return $permissions;
    }

    public function hasPermission(string $permission, ?int $organization = null): bool
    {
        if (!in_array($permission, $this->permissions(), true)) return false;
        if (!in_array(explode('.', $permission, 2)[0], OrganizationRole::DOMAINS, true)) return true;
        $request = request();
        $organization ??= (int) $request->route('organization');
        if (!$organization || !$this->exists) return true;
        $key = 'role.limit.'.$organization.'.'.$this->getKey();
        if (!$request->route() || $request->user()?->getKey() !== $this->getKey()) {
            $allowed = OrganizationRole::limit($this,$organization);
        } else {
            if (!$request->attributes->has($key)) $request->attributes->set($key,OrganizationRole::limit($this,$organization));
            $allowed = $request->attributes->get($key);
        }
        return $allowed === null || in_array($permission, $allowed, true);
    }

    public function summary(): array
    {
        return [
            'id' => $this->getKey(),
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->platform_role === self::ROLES['super_admin'] ? 'super_admin' : 'admin',
            'active' => $this->active,
            'restricted_access' => $this->platform_role === 'auditor',
        ];
    }
}
