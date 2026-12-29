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
    protected $hidden = ['password', 'password_vault', 'session_version', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_step'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'active' => 'boolean', 'session_version' => 'integer', 'platform_role_id' => 'integer', 'deleted_at' => 'datetime', 'two_factor_confirmed_at' => 'datetime', 'suspended_at' => 'datetime', 'user_level' => 'integer', 'vicidial' => 'array'];
    }

    public function customPlatformRole(): BelongsTo
    {
        return $this->belongsTo(PlatformRole::class, 'platform_role_id');
    }

    /** Keeps the password an administrator set, encrypted, for a Super Admin to read back later. Call before save(). */
    public function rememberPassword(string $plain): static
    {
        return $this->forceFill(['password_vault' => \Illuminate\Support\Facades\Crypt::encryptString($plain)]);
    }

    /** The remembered password, or null when none was stored (the person set it themselves, or the account is older than the vault). */
    public function rememberedPassword(): ?string
    {
        if ($this->password_vault === null) {
            return null;
        }
        try {
            return \Illuminate\Support\Facades\Crypt::decryptString($this->password_vault);
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return null;
        }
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

    /**
     * VICIdial Admin Interface Options for a level 8 Admin: a permission is taken away when every option that grants
     * it is set to 0. They never add more than the Admin role allows, and never apply to a Super Admin.
     */
    /** Held by the Campaign Admin role only (never grantable by hand): create, edit and remove Team Leads and agents of its own campaigns. */
    public const CAMPAIGN_ADMIN_PERMISSION = 'identity.users.manage_campaign';

    public const ADMIN_OPTIONS = [
        'reports.read' => ['view_reports'],
        'monitoring.read' => ['view_reports'],
        'reports.manage' => ['export_reports'],
        'identity.users.create_custom' => ['modify_users'],
        'campaigns.manage' => ['modify_campaigns', 'delete_campaigns'],
        'leads.manage' => ['modify_lists', 'delete_lists', 'load_leads', 'modify_leads'],
        'compliance.manage' => ['delete_from_dnc'],
        'inbound.manage' => ['modify_ingroups', 'delete_ingroups', 'modify_inbound_dids', 'delete_inbound_dids'],
        'carriers.manage' => ['modify_carriers', 'modify_phones'],
        'organizations.manage' => ['modify_usergroups', 'delete_user_groups'],
        'agents.manage' => ['modify_remoteagents', 'delete_remote_agents'],
        'routing.manage' => ['modify_call_times', 'delete_call_times', 'modify_custom_dialplans'],
        'callbacks.manage' => ['modify_statuses'],
        'recordings.manage' => ['modify_audiostore', 'modify_moh', 'modify_voicemail'],
        'integrations.manage' => ['vdc_agent_api_access'],
    ];

    /** The built-in roles of the user levels: 1 Agent, 2-3 Team Lead, 7 Admin, 8 Super Admin. Levels 4-6 are custom roles (see roleForLevel). */
    public const LEVEL_ROLES = [1 => 'agent', 2 => 'team_lead', 3 => 'team_lead', 7 => 'admin', 8 => 'super_admin'];

    /** The role code a level stands for; QA, Campaign Admin and Operations Admin are looked up by name. Null when that role does not exist. */
    public static function roleForLevel(int $level): ?string
    {
        if (isset(self::LEVEL_ROLES[$level])) {
            return self::LEVEL_ROLES[$level];
        }
        $name = UserLevels::NAMED_ROLES[$level] ?? null;
        $id = $name === null ? null : PlatformRole::query()->where('name_key', $name)->value('id');

        return $id === null ? null : 'custom:'.$id;
    }

    /** The VICIdial user level: the saved one while it still matches the role, otherwise the role's own level. */
    public function userLevel(): int
    {
        if ($this->user_level !== null) {
            return (int) $this->user_level;
        }
        $code = array_search($this->platform_role, self::ROLES, true) ?: ($this->isCustomRole() ? 'custom:'.$this->platform_role_id : 'agent');
        $saved = (int) ($this->vicidial['user_level'] ?? 0);
        if ($saved >= 1 && $saved <= UserLevels::SUPER && self::roleForLevel($saved) === $code) {
            return $saved;
        }

        return match ($code) { 'super_admin' => 8, 'admin' => 7, 'team_lead' => 2, default => str_starts_with($code, 'custom:') ? 2 : 1 };
    }

    /** @param list<string> $permissions @return list<string> */
    private function withAdminOptions(array $permissions): array
    {
        $options = $this->vicidial['settings'] ?? null;
        if (! is_array($options)) {
            return $permissions;
        }
        $off = fn (string $key): bool => (string) ($options[$key] ?? '1') === '0';
        $removed = [];
        foreach (self::ADMIN_OPTIONS as $permission => $keys) {
            if (array_reduce($keys, fn (bool $all, string $key): bool => $all && $off($key), true)) {
                $removed[] = $permission;
            }
        }
        if (in_array('reports.read', $removed, true)) {
            $removed[] = 'reports.manage';
        }

        return array_values(array_diff($permissions, $removed));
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

        // The user group's Allowed User Groups: in a workspace where the Admin's own group lists some, only members of those groups are visible.
        foreach (DB::table('organization_memberships as m')->join('configuration_records as c', function ($join): void {
            $join->on('c.organization_id', '=', 'm.organization_id')->where('c.kind', 'user-group-vicidial')->whereRaw('c.name = m.team_id::text')->whereNull('c.deleted_at');
        })->where('m.user_id', $actor->id)->get(['m.organization_id', 'c.fields']) as $row) {
            $allowed = array_map('intval', json_decode((string) $row->fields, true)['admin_viewable_groups'] ?? []);
            if ($allowed !== []) {
                $query->whereNotExists(fn ($hidden) => $hidden->select(DB::raw(1))->from('organization_memberships as v')
                    ->whereColumn('v.user_id', 'users.id')->where('v.organization_id', $row->organization_id)
                    ->where(fn ($outside) => $outside->whereNull('v.team_id')->orWhereNotIn('v.team_id', $allowed)));
            }
        }

        // An Admin (the one who adds and edits people) sees and edits everybody except Super Admins.
        if ($actor->hasPermission('identity.users.create_custom') && ! $actor->hasPermission(self::CAMPAIGN_ADMIN_PERMISSION)) {
            // Still only the people of the workspaces the Admin belongs to.
            return $query->where('users.platform_role', '<>', self::ROLES['super_admin'])->whereIn('users.id', DB::table('organization_memberships')
                ->select('user_id')->whereIn('organization_id', Organization::visibleTo($actor)->select('o.id')));
        }

        // Campaign isolation: an Admin only sees users who share at least one assigned campaign with them
        // (a user with no campaign is not visible until one is assigned).
        // A Campaign Admin sees only the Team Leads and agents of their campaigns; every other actor sees agents and custom-role users.
        $visibleRoles = $actor->hasPermission(self::CAMPAIGN_ADMIN_PERMISSION) ? [self::ROLES['team_lead'], self::ROLES['agent']] : ['custom', self::ROLES['agent']];

        return $query->whereIn('users.platform_role', $visibleRoles)->whereIn('users.id', DB::table('organization_memberships')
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
            // A Campaign Admin also runs the people of their own campaign: it creates and manages Team Leads and agents there.
            $own = $this->customPlatformRole?->name_key === 'campaign admin' ? [self::CAMPAIGN_ADMIN_PERMISSION] : [];

            return array_values(array_unique(['softphone.read', ...$own, ...($this->customPlatformRole?->extraPermissions() ?? [])]));
        }

        $permissions = match ($this->platform_role) {
            'admin' => ['identity.users.read', 'identity.users.manage', 'identity.users.suspend', 'identity.users.reset_two_factor', 'identity.sessions.revoke', 'identity.audit.read',
                'identity.roles.read', 'identity.roles.manage', 'organizations.create', 'settings.read', 'settings.manage', 'softphone.read'],
            'operator' => ['identity.users.read', 'identity.users.create_custom', 'identity.roles.read'],
            'auditor' => ['identity.audit.read', 'softphone.read'],
            'agent' => ['agent-portal.read', 'softphone.read'],
            // Reads only, within the campaigns the Team Lead is assigned to: dashboard, live monitoring, users and call history.
            'team_lead' => ['identity.users.read', 'identity.users.manage_team', 'organizations.read', 'campaigns.read', 'monitoring.read', 'monitoring.listen', 'calls.read', 'agents.read', 'softphone.read'],
            default => [],
        };
        if (in_array($this->platform_role, self::STORED_ROLES, true)) {
            $permissions[] = 'qa.review';
            if ($this->platform_role !== 'auditor') {
                $permissions[] = 'monitoring.listen';   // listen to an agent's live call
            }
            foreach (self::SCOPED_DOMAINS as $domain) {
                $permissions[] = $domain.'.read';
                if ($this->platform_role !== 'auditor') {
                    $permissions[] = $domain.'.manage';
                }
            }
        }
        if ($this->platform_role === self::ROLES['admin']) {
            $permissions = $this->withAdminOptions($permissions);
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
            'status' => UserLevels::status($this),
            'level' => UserLevels::for($this),
            'user_level' => UserLevels::for($this),
            'level_name' => UserLevels::name(UserLevels::for($this)),
            'restricted_access' => $this->platform_role === 'auditor',
        ];
    }
}
