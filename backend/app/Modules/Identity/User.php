<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Organizations\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

final class User extends Authenticatable
{
    use HasApiTokens;

    // Persist the original built-in identifiers for existing accounts and audit records.
    public const ROLES = ['admin' => 'operator', 'super_admin' => 'admin', 'agent' => 'agent', 'team_lead' => 'team_lead'];

    private const STORED_ROLES = ['operator', 'admin', 'auditor'];

    private const SCOPED_DOMAINS = ['organizations', 'agents', 'compliance', 'leads', 'campaigns', 'calls', 'inbound', 'carriers',
        'routing', 'dialing', 'callbacks', 'recordings', 'monitoring', 'reports', 'provider'];

    protected $fillable = ['name', 'email', 'password', 'platform_role', 'platform_role_id'];
    protected $hidden = ['password', 'session_version'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'active' => 'boolean', 'session_version' => 'integer', 'platform_role_id' => 'integer', 'deleted_at' => 'datetime', 'vicidial' => 'array'];
    }

    public function customPlatformRole(): BelongsTo
    {
        return $this->belongsTo(PlatformRole::class, 'platform_role_id');
    }

    public function isSuperAdmin(): bool
    {
        return $this->platform_role === self::ROLES['super_admin'];
    }

    public function isCustomRole(): bool
    {
        return $this->platform_role === 'custom';
    }

    public function isAgent(): bool
    {
        return $this->platform_role === self::ROLES['agent'];
    }

    /** VICIdial user level → this app's role: 1-6 Agent, 7 Team Lead, 8 Admin, 9 Super Admin. */
    public const LEVEL_ROLES = [1 => 'agent', 2 => 'agent', 3 => 'agent', 4 => 'agent', 5 => 'agent', 6 => 'agent', 7 => 'team_lead', 8 => 'admin', 9 => 'super_admin'];

    /** The VICIdial user level: the saved one while it still matches the role, otherwise the role's own level. */
    public function userLevel(): int
    {
        $code = array_search($this->platform_role, self::ROLES, true) ?: ($this->isCustomRole() ? 'agent' : 'agent');
        $saved = (int) ($this->vicidial['user_level'] ?? 0);
        if ($saved >= 1 && $saved <= 9 && self::LEVEL_ROLES[$saved] === $code) {
            return $saved;
        }

        return match ($code) { 'super_admin' => 9, 'admin' => 8, 'team_lead' => 7, default => 1 };
    }

    public function isTeamLead(): bool
    {
        return $this->platform_role === self::ROLES['team_lead'];
    }

    public function scopeVisibleInIdentityDirectory(Builder $query, User $actor): Builder
    {
        $query->whereNull('users.deleted_at');
        if ($actor->isSuperAdmin()) {
            return $query;
        }

        // Campaign isolation: an Admin only sees users who share at least one assigned campaign with them
        // (a user with no campaign is not visible until one is assigned).
        return $query->whereIn('users.platform_role', ['custom', self::ROLES['agent']])->whereIn('users.id', DB::table('organization_memberships')
            ->select('user_id')->whereIn('organization_id', Organization::visibleTo($actor)->select('o.id')))
            ->whereExists(fn ($shared) => $shared->select(DB::raw(1))->from('campaign_assignments as theirs')
                ->join('campaign_assignments as mine', fn ($join) => $join->on('mine.campaign_id', '=', 'theirs.campaign_id')
                    ->on('mine.organization_id', '=', 'theirs.organization_id'))
                ->whereColumn('theirs.user_id', 'users.id')->where('mine.user_id', $actor->id));
    }

    public function permissions(): array
    {
        if (! $this->active) {
            return [];
        }
        if ($this->isCustomRole()) {
            return ['softphone.read'];
        }

        $permissions = match ($this->platform_role) {
            'admin' => ['identity.users.read', 'identity.users.manage', 'identity.sessions.revoke', 'identity.audit.read',
                'identity.roles.read', 'identity.roles.manage', 'organizations.create', 'settings.read', 'settings.manage', 'softphone.read'],
            'operator' => ['identity.users.read', 'identity.users.create_custom', 'identity.roles.read'],
            'auditor' => ['identity.audit.read', 'softphone.read'],
            'agent' => ['agent-portal.read', 'softphone.read'],
            // Reads only, within the campaigns the Team Lead is assigned to: dashboard, live monitoring, users and call history.
            'team_lead' => ['identity.users.read', 'identity.users.manage_team', 'organizations.read', 'campaigns.read', 'monitoring.read', 'calls.read', 'agents.read', 'softphone.read'],
            default => [],
        };
        if (in_array($this->platform_role, self::STORED_ROLES, true)) {
            $permissions[] = 'qa.review';
            foreach (self::SCOPED_DOMAINS as $domain) {
                $permissions[] = $domain.'.read';
                if ($this->platform_role !== 'auditor') {
                    $permissions[] = $domain.'.manage';
                }
            }
        }
        if ($this->isSuperAdmin()) {
            array_push($permissions, 'system.read', 'system.manage', 'security.manage', 'billing.read', 'billing.manage', 'integrations.read', 'integrations.manage');
        } elseif ($this->platform_role === self::ROLES['admin']) {
            array_push($permissions, 'system.read', 'billing.read', 'billing.manage', 'integrations.read', 'integrations.manage');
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
            'role' => $this->isCustomRole() ? $this->customPlatformRole->code()
                : (array_search($this->platform_role, self::ROLES, true) ?: 'admin'),
            ...($this->isCustomRole() ? ['role_name' => $this->customPlatformRole->name] : []),
            'active' => $this->active,
            'restricted_access' => $this->platform_role === 'auditor',
        ];
    }
}
