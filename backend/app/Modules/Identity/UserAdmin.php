<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Agents\SoftphoneDids;
use App\Modules\Carriers\InventoryProfiles;
use App\Modules\Workspace\ConfigurationRecord;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class UserAdmin
{
    public function __construct(private readonly InventoryProfiles $extensions) {}

    public function create(Request $request, array $values): User
    {
        try {
            return DB::transaction(function () use ($request, $values): User {
                $actor = User::query()->lockForUpdate()->findOrFail($request->user()->id);
                Gate::forUser($actor)->authorize('createWithRole', [User::class, $values['role']]);
                $assignment = PlatformRole::assignment($values['role']);
                $organization = null;
                $extension = $values['extension_id'] ?? null;
                // One number for both directions (did), or an inbound and an outbound number of their own.
                $inbound = $values['inbound_did'] ?? $values['did'] ?? null;
                $outbound = $values['outbound_did'] ?? $values['did'] ?? null;
                $did = $inbound ?? $outbound;
                $extensionNumber = $values['extension_number'] ?? null;
                if ($extension !== null && $extensionNumber !== null) {
                    throw ValidationException::withMessages(['extension_number' => ['Choose an existing extension or type a number, not both.']]);
                }
                $team = $values['team_id'] ?? null;
                if ($team !== null && $values['role'] !== 'agent') {
                    throw ValidationException::withMessages(['team_id' => ['Choose the Agent role to set a user group during creation.']]);
                }
                if ($values['role'] === 'agent' || $values['role'] === 'team_lead' || $assignment['platform_role_id'] !== null || $extension !== null || $extensionNumber !== null || $did !== null) {
                    if (! isset($values['organization_id'])) {
                        throw ValidationException::withMessages(['organization_id' => ['Choose a workspace for this user.']]);
                    }
                    // A Campaign Admin is a member of the workspace without managing it: they may add people to their own campaign only.
                    $organization = DirectoryAccess::scope($actor, $values['organization_id'], $actor->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION) ? 'view' : 'manage', true);
                    if ($team !== null && !$organization->teams()->whereKey($team)->exists()) {
                        throw ValidationException::withMessages(['team_id' => ['Choose a user group in this workspace.']]);
                    }
                    if ($extension !== null || $extensionNumber !== null || $did !== null) {
                        abort_unless($actor->hasPermission('carriers.manage', $organization->id) || $actor->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION), 403);
                        abort_unless($actor->hasPermission('organizations.read', $organization->id), 403);
                    }
                } elseif (isset($values['organization_id'])) {
                    throw ValidationException::withMessages(['organization_id' => ['Choose Agent, a custom Softphone role or an extension to set a workspace.']]);
                }
                if (isset($values['level']) && ! $actor->isSuperAdmin() && $values['level'] >= UserLevels::for($actor)) {
                    throw ValidationException::withMessages(['level' => ['Choose a level below your own.']]);
                }
                $user = User::create(['name' => $values['name'], 'email' => $values['email'],
                    'password' => $values['password'], ...$assignment])->forceFill(['user_level' => $values['level'] ?? null])->rememberPassword((string) $values['password']);
                $user->save();
                $user->refresh();
                AuditTrail::record($request, 'identity.user.created', 'platform', $user->id);
                if ($organization !== null) {
                    $organization->members()->attach($user->id, ['role' => 'viewer', 'team_id' => $team]);
                    AuditTrail::record($request, 'membership.created', 'organization:'.$organization->id, $user->id);
                    $teamLead = $values['team_lead_id'] ?? null;
                    if ($teamLead !== null && ! DB::table('users')->join('organization_memberships as m', 'm.user_id', '=', 'users.id')->where('m.organization_id', $organization->id)
                        ->where('users.id', $teamLead)->where('users.platform_role', 'team_lead')->where('users.active', true)->whereNull('users.deleted_at')->exists()) {
                        throw ValidationException::withMessages(['team_lead_id' => ['Choose a Team Lead of this workspace.']]);
                    }
                    if ($values['role'] === 'agent') {
                        // The new agent also shows under Manage Agents.
                        \App\Modules\Agents\RegisteredAgent::forAccount($organization->id, $user->id, $user->name, $teamLead);
                    }
                    $inventory = app(\App\Modules\Campaigns\UnassignedDids::class);
                    $free = collect($inventory->list($organization->id));
                    // A number typed here that is not in the inventory yet is added to it (approved) and given to this agent.
                    // A number somebody already uses, or one that is in the inventory in another state, is still refused.
                    foreach (array_unique(array_filter([(string) $inbound, (string) $outbound])) as $given) {
                        $national = SoftphoneDids::national($given);
                        if ($national === '' || $free->firstWhere('number', $national) !== null || $inventory->known($organization->id, $national) || isset($inventory->used($organization->id)[$national])) {
                            continue;
                        }
                        abort_unless($actor->hasPermission('inbound.manage', $organization->id) || $actor->hasPermission(User::CAMPAIGN_ADMIN_PERMISSION), 403);
                        $entry = $inventory->register($organization->id, $national, $actor->id);
                        $free->push($entry);
                        AuditTrail::record($request, 'inbound.destination_registered', 'organization:'.$organization->id, $entry['destination_id']);
                    }
                    $pickIn = $inbound === null ? null : $free->firstWhere('number', SoftphoneDids::national((string) $inbound));
                    $pickOut = $outbound === null ? null : $free->firstWhere('number', SoftphoneDids::national((string) $outbound));
                    if ($inbound !== null && $pickIn === null) {
                        throw ValidationException::withMessages([isset($values['inbound_did']) ? 'inbound_did' : 'did' => ['This number is already used by '.$inventory->holder($organization->id, SoftphoneDids::national((string) $inbound)).'. Choose a number from the list or a number nobody uses.']]);
                    }
                    if ($outbound !== null && $pickOut === null) {
                        throw ValidationException::withMessages([isset($values['outbound_did']) ? 'outbound_did' : 'did' => ['This number is already used by '.$inventory->holder($organization->id, SoftphoneDids::national((string) $outbound)).'. Choose a number from the list or a number nobody uses.']]);
                    }
                    if ($values['role'] === 'team_lead' && $extensionNumber === null && $extension === null) {
                        // A Team Lead gets a line of their own automatically, so they can listen to calls on Live monitoring.
                        $extensionNumber = app(\App\Modules\Carriers\NextExtension::class)->number($organization->id);
                    }
                    if ($extensionNumber !== null) {
                        $extension = $this->extensionForNumber($organization->id, $extensionNumber, $user);
                    } elseif ($did !== null) {
                        // A number needs an extension to ring: the chosen one, or the first free softphone extension.
                        $extension ??= ConfigurationRecord::where('organization_id', $organization->id)->where('kind', 'extension-profiles')
                            ->where('fields->status', 'Active')->where('fields->softphone', 'Yes')->whereNull('fields->assigned_user_id')->orderBy('id')->value('id');
                        if ($extension === null) {
                            throw ValidationException::withMessages(['did' => ['There is no free extension to give this number to. Add an extension first.']]);
                        }
                    }
                    if ($extension !== null) {
                        $this->extensions->assignAvailableExtension($organization->id, $extension, $user);
                        AuditTrail::record($request, 'configuration.extension-profiles.updated', 'organization:'.$organization->id, $extension);
                    }
                    if ($did !== null) {
                        $profile = ConfigurationRecord::where('organization_id', $organization->id)->where('kind', 'extension-profiles')->lockForUpdate()->findOrFail($extension);
                        if ($pickOut !== null) {
                            // The outbound number is the extension's caller ID.
                            $profile->fields = [...$profile->fields, 'caller_id' => $pickOut['number']];
                            $profile->version++;
                            $profile->save();
                        }
                        if ($pickIn !== null) {
                            // The inbound number rings the extension.
                            $preference = ConfigurationRecord::where('organization_id', $organization->id)->where('kind', 'did-preferences')->where('name', (string) $pickIn['destination_id'])->first()
                                ?? (new ConfigurationRecord())->forceFill(['organization_id' => $organization->id, 'kind' => 'did-preferences', 'name' => (string) $pickIn['destination_id']]);
                            $preference->fields = [...($preference->exists ? $preference->fields : []), 'active' => true, 'route_type' => 'extension', 'route_id' => $profile->id, 'description' => $pickIn['display']];
                            $preference->version = ($preference->version ?? 0) + 1;
                            $preference->save();
                            AuditTrail::record($request, 'configuration.did-preferences.updated', 'organization:'.$organization->id, $pickIn['destination_id']);
                        }
                    }
                }

                if ($values['role'] === 'super_admin') {
                    SuperAdminWorkspaces::join($request, $actor, $user->id);
                }

                return $user;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => ['Email is already in use.']]);
        }
    }

    /**
     * The extension profile for a typed number: an unassigned one that exists is reused, a free number gets a new
     * inventory entry (EXT-<number>), and one that belongs to somebody else is refused. Asterisk's own endpoint is the operator's.
     */
    private function extensionForNumber(int $organization, string $number, User $user): int
    {
        $existing = ConfigurationRecord::where('organization_id', $organization)->where('kind', 'extension-profiles')->where('fields->number', $number)->lockForUpdate()->first();
        if ($existing !== null) {
            if (isset($existing->fields['assigned_user_id'])) {
                throw ValidationException::withMessages(['extension_number' => ['Extension '.$number.' is already assigned to another user.']]);
            }

            return (int) $existing->id;
        }
        $code = 'EXT-'.$number;
        $asset = \App\Modules\Carriers\CarrierAsset::where('organization_id', $organization)->where('code', $code)->first();
        if ($asset !== null && $asset->archived_at !== null) {
            throw ValidationException::withMessages(['extension_number' => ['Extension '.$number.' is archived. Choose another number.']]);
        }
        $asset ??= \App\Modules\Carriers\CarrierAsset::create(['organization_id' => $organization, 'code' => $code, 'name' => $user->name, 'kind' => 'endpoint']);
        $profile = new ConfigurationRecord();
        $profile->organization_id = $organization;
        $profile->kind = 'extension-profiles';
        $profile->name = $user->name;
        $profile->fields = ['asset_code' => $code, 'number' => $number, 'status' => 'Active', 'override' => 'No', 'softphone' => 'Yes', 'voicemail' => 'Yes', 'ring_seconds' => 30];
        $profile->version = 1;
        $profile->save();

        return (int) $profile->id;
    }

    public function change(Request $request, int $id, string $ability, array $changes = []): User
    {
        return DB::transaction(function () use ($request, $id, $ability, $changes): User {
            // Serialize authorization changes affecting either participant in a consistent order.
            $actorId = $request->user()->id;
            $users = User::query()->whereIn('id', [$actorId, $id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $users->get($actorId);
            // Suspending and ending sessions have their own permissions, separate from full user management.
            $allowed = match ($ability) {
                'revokeSessions' => ['identity.sessions.revoke'],
                'suspend', 'resume' => ['identity.users.manage', 'identity.users.suspend'],
                default => ['identity.users.manage'],
            };
            // A Team Lead may act on their own agents; the policy below checks which ones.
            $allowed[] = 'identity.users.manage_team';
        $allowed[] = 'identity.users.create_custom';
            $allowed[] = User::CAMPAIGN_ADMIN_PERMISSION;
            abort_unless($actor && collect($allowed)->contains(fn (string $permission) => $actor->hasPermission($permission)), 403);
            $user = $users->get($id);
            abort_unless($user, 404);
            // Without full user management an actor only reaches the accounts the directory shows them.
            if (! $actor->hasPermission('identity.users.manage')) {
                abort_unless(User::query()->visibleInIdentityDirectory($actor)->whereKey($id)->exists(), 404);
            }
            Gate::forUser($actor)->authorize($ability, $user);

            $invalidate = $ability !== 'update';
            if ($ability === 'update') {
                if (isset($changes['role'])) {
                    $assignment = PlatformRole::assignment($changes['role']);
                    if ($assignment['platform_role'] !== $user->platform_role || $assignment['platform_role_id'] !== $user->platform_role_id) {
                        abort_if($actor->is($user), 403);
                        abort_unless($actor->hasPermission('identity.users.manage'), 403, 'A Team Lead cannot change roles.');
                        // Only a Super Admin hands out the Super Admin role, and one must always remain.
                        abort_if($assignment['platform_role'] === User::ROLES['super_admin'] && ! $actor->isSuperAdmin(), 403);
                        if ($user->isSuperAdmin() && ! self::anotherSuperAdmin($user->id)) {
                            throw ValidationException::withMessages(['role' => ['At least one active Super Admin must remain.']]);
                        }
                        AuditTrail::record($request, 'identity.user.role.changed', 'platform', $id,
                            ['from' => self::roleCode($user), 'to' => $assignment['platform_role'] === 'custom' ? 'custom:'.$assignment['platform_role_id'] : $assignment['platform_role']]);
                        $user->fill($assignment);
                        $invalidate = true;
                        if ($user->isSuperAdmin()) {
                            SuperAdminWorkspaces::join($request, $actor, $user->id);
                        }
                    }
                }
                $user->name = $changes['name'] ?? $user->name;
                if (isset($changes['email']) && $changes['email'] !== $user->email) {
                    if (User::query()->where('email', $changes['email'])->whereKeyNot($user->id)->exists()) {
                        throw ValidationException::withMessages(['email' => ['Email is already in use.']]);
                    }
                    AuditTrail::record($request, 'identity.user.email.changed', 'platform', $id);
                    $user->email = $changes['email'];
                }
                if (isset($changes['password'])) {
                    // A new password signs the person out everywhere; the audit trail records that it changed, never what it is.
                    $user->password = $changes['password'];
                    $user->rememberPassword((string) $changes['password']);
                    AuditTrail::record($request, 'identity.user.password.changed', 'platform', $id);
                    $invalidate = true;
                }
                if (isset($changes['receives_queue_calls']) && $changes['receives_queue_calls'] !== (bool) $user->receives_queue_calls) {
                    AuditTrail::record($request, 'identity.user.queue_calls.changed', 'platform', $id, ['from' => (int) $user->receives_queue_calls, 'to' => (int) $changes['receives_queue_calls']]);
                    $user->receives_queue_calls = $changes['receives_queue_calls'];
                }
                if (isset($changes['inbound_answer']) && $changes['inbound_answer'] !== (string) $user->inbound_answer) {
                    AuditTrail::record($request, 'identity.user.inbound_answer.changed', 'platform', $id, ['from' => (string) $user->inbound_answer, 'to' => $changes['inbound_answer']]);
                    $user->inbound_answer = $changes['inbound_answer'];
                }
                if (isset($changes['level']) && $changes['level'] !== UserLevels::for($user)) {
                    if (! UserLevels::mayAssign($actor, $user, $changes['level'])) {
                        throw ValidationException::withMessages(['level' => ['You can only set levels below your own, for people below your level.']]);
                    }
                    abort_if($user->isSuperAdmin(), 422, 'The Super Admin level is fixed.');
                    AuditTrail::record($request, 'identity.user.level.changed', 'platform', $id, ['from' => UserLevels::for($user), 'to' => $changes['level']]);
                    $user->user_level = $changes['level'];
                }
            } elseif ($ability === 'suspend' || $ability === 'resume') {
                $user->suspended_at = $ability === 'suspend' ? now() : null;
                $invalidate = $ability === 'suspend';
            } elseif ($ability === 'deactivate') {
                $user->active = false;
            } elseif ($ability === 'delete') {
                // The row stays for history; access, workspaces, campaigns and the address are released.
                $user->active = false;
                $user->deleted_at = now();
                $user->email = 'deleted-'.$user->id.'-'.now()->format('YmdHis').'@deleted.invalid';
                // Its extension, outbound number and inbound routes are given back, so they can be used for someone else.
                \App\Modules\Carriers\ReleaseUserLines::forUser($id);
                DB::table('campaign_assignments')->where('user_id', $id)->delete();
                DB::table('organization_memberships')->where('user_id', $id)->delete();
                DB::table('agent_registrations')->where('user_id', $id)->whereNull('deleted_at')->update(['deleted_at' => now()]);
                DB::table('chat_conversations')->where('user_id', $id)->delete();
                DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $id)->delete();
            }
            if ($invalidate) {
                $user->session_version++;
                DB::table('sessions')->where('user_id', $id)->delete();
            }
            if (in_array($ability, ['suspend', 'deactivate', 'revokeSessions'], true)) {
                // API keys are credentials too: they stop working together with the sessions.
                DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $id)->delete();
            }
            $user->save();
            $action = match ($ability) {
                'deactivate' => 'identity.user.deactivated',
                'suspend' => 'identity.user.suspended',
                'resume' => 'identity.user.resumed',
                'delete' => 'identity.user.deleted',
                'revokeSessions' => 'identity.sessions.revoked',
                default => 'identity.user.updated',
            };
            AuditTrail::record($request, $action, 'platform', $id);

            return $user;
        }, 3);
    }

    /** Stored role identifier, as kept in the audit details (for example operator, agent, custom:3). */
    private static function roleCode(User $user): string
    {
        return $user->platform_role === 'custom' ? 'custom:'.$user->platform_role_id : (string) $user->platform_role;
    }

    private static function anotherSuperAdmin(int $except): bool
    {
        return User::query()->where('platform_role', User::ROLES['super_admin'])->where('active', true)
            ->whereNull('suspended_at')->whereNull('deleted_at')->whereKeyNot($except)->exists();
    }
}
