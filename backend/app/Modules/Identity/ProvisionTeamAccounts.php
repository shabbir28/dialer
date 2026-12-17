<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Creates the three working roles (Campaign Admin, Operations Admin, QA) as custom platform roles and one account for each,
 * through the same services the Users screen uses, so the audit trail, role limits and workspace membership all apply.
 * Safe to repeat: an existing role or account is left alone. Passwords are never stored in the repository.
 */
final class ProvisionTeamAccounts extends Command
{
    protected $signature = 'identity:provision-team-accounts
        {--organization= : Workspace id (default: the first workspace)}
        {--actor= : Email of the Super Admin that performs it (default: the first Super Admin)}
        {--password= : One password for the new accounts (default: a random one per account, shown once)}';

    protected $description = 'Create the Campaign Admin, Operations Admin and QA roles and one local account for each';

    /** @var array<string, array{name: string, email: string, user: string, permissions: list<string>, level: int, all_campaigns?: bool}> */
    private const TEAM = [
        'campaign_admin' => [
            'name' => 'Campaign Admin', 'email' => 'campaign.admin@goconnectivo.com', 'user' => 'Campaign Admin',
            'level' => 5, 'permissions' => TeamRoles::PERMISSIONS['Campaign Admin'], 'all_campaigns' => true,
        ],
        'operations_admin' => [
            'name' => 'Operations Admin', 'email' => 'operations.admin@goconnectivo.com', 'user' => 'Operations Admin',
            'level' => 6, 'permissions' => TeamRoles::PERMISSIONS['Operations Admin'], 'all_campaigns' => true,
        ],
        'qa' => [
            'name' => 'QA', 'email' => 'qa@goconnectivo.com', 'user' => 'QA Reviewer',
            'level' => 4, 'permissions' => TeamRoles::PERMISSIONS['QA'],
        ],
    ];

    /**
     * Everyone except a Super Admin sees only the campaigns assigned to them, so an admin account that should work on every
     * campaign gets each one of the workspace assigned. Repeating it only adds campaigns that were created since.
     */
    private function assignAllCampaigns(int $user, int $organization): int
    {
        $added = 0;
        foreach (DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')->pluck('id') as $campaign) {
            $added += DB::table('campaign_assignments')->insertOrIgnore(['organization_id' => $organization, 'user_id' => $user, 'campaign_id' => (int) $campaign, 'created_at' => now()]);
        }

        return $added;
    }

    public function handle(PlatformRoleAdmin $roles, UserAdmin $users): int
    {
        if (! app()->environment('local')) {
            $this->error('This command only runs in a local development environment.');

            return self::FAILURE;
        }
        $actor = $this->option('actor')
            ? User::query()->where('email', strtolower((string) $this->option('actor')))->first()
            : User::query()->where('platform_role', User::ROLES['super_admin'])->orderBy('id')->first();
        $organization = $this->option('organization') ?: DB::table('organizations')->orderBy('id')->value('id');
        if (! $actor || ! $organization) {
            $this->error('A Super Admin and a workspace are needed first.');

            return self::FAILURE;
        }
        $request = Request::create('/', 'POST');
        $request->headers->set('X-Request-ID', (string) Str::uuid());
        // Binding the request makes the framework reset its user resolver, so the actor is set afterwards.
        app()->instance('request', $request);
        $request->setUserResolver(fn () => $actor);

        $rows = [];
        foreach (self::TEAM as $team) {
            try {
                $role = PlatformRole::query()->where('name_key', Str::lower($team['name']))->first();
                // A role that already exists is brought up to date, so a changed permission list reaches it on the next run.
                $role = $role === null ? $roles->save($request, $team['name'], null, null, $team['permissions'])
                    : (array_diff($team['permissions'], $role->extraPermissions()) !== [] || array_diff($role->extraPermissions(), $team['permissions']) !== []
                        ? $roles->save($request, $role->name, $role->id, $role->name, $team['permissions']) : $role);
                $existing = User::query()->where('email', $team['email'])->first();
                if ($existing) {
                    $result = 'already exists';
                    $password = '—';
                } else {
                    $password = (string) ($this->option('password') ?: Str::password(16, symbols: false));
                    $existing = $users->create($request, ['name' => $team['user'], 'email' => $team['email'], 'password' => $password,
                        'role' => $role->code(), 'level' => $team['level'], 'organization_id' => (int) $organization]);
                    $result = 'created';
                }
                if (($team['all_campaigns'] ?? false) === true) {
                    $result .= ', '.$this->assignAllCampaigns((int) $existing->id, (int) $organization).' campaigns assigned';
                }
                $rows[] = [$team['name'], $team['email'], $result, $password];
            } catch (Throwable $error) {
                $this->error($team['name'].": ".$error->getMessage()." @ ".basename($error->getFile()).":".$error->getLine());

                return self::FAILURE;
            }
        }
        $this->table(['Role', 'Email', 'Result', 'Password (shown once)'], $rows);

        return self::SUCCESS;
    }
}
