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

    /** @var array<string, array{name: string, email: string, user: string, permissions: list<string>}> */
    private const TEAM = [
        'campaign_admin' => [
            'name' => 'Campaign Admin', 'email' => 'campaign.admin@goconnectivo.com', 'user' => 'Campaign Admin',
            'permissions' => ['organizations.read', 'campaigns.read', 'campaigns.manage', 'leads.read', 'leads.manage', 'dialing.read', 'dialing.manage',
                'callbacks.read', 'callbacks.manage', 'compliance.read', 'agents.read', 'calls.read', 'monitoring.read', 'reports.read', 'identity.users.read'],
        ],
        'operations_admin' => [
            'name' => 'Operations Admin', 'email' => 'operations.admin@goconnectivo.com', 'user' => 'Operations Admin',
            'permissions' => ['organizations.read', 'agents.read', 'agents.manage', 'calls.read', 'calls.manage', 'inbound.read', 'inbound.manage',
                'routing.read', 'routing.manage', 'monitoring.read', 'monitoring.manage', 'campaigns.read', 'dialing.read', 'callbacks.read', 'reports.read',
                'recordings.read', 'carriers.read', 'identity.users.read', 'identity.users.suspend', 'identity.sessions.revoke'],
        ],
        'qa' => [
            'name' => 'QA', 'email' => 'qa@goconnectivo.com', 'user' => 'QA Reviewer',
            'permissions' => ['organizations.read', 'qa.review', 'recordings.read', 'calls.read', 'agents.read', 'campaigns.read', 'reports.read'],
        ],
    ];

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
                $role = PlatformRole::query()->where('name_key', Str::lower($team['name']))->first()
                    ?? $roles->save($request, $team['name'], null, null, $team['permissions']);
                $existing = User::query()->where('email', $team['email'])->first();
                if ($existing) {
                    $rows[] = [$team['name'], $team['email'], 'already exists', '—'];

                    continue;
                }
                $password = (string) ($this->option('password') ?: Str::password(16, symbols: false));
                $users->create($request, ['name' => $team['user'], 'email' => $team['email'], 'password' => $password,
                    'role' => $role->code(), 'organization_id' => (int) $organization]);
                $rows[] = [$team['name'], $team['email'], 'created', $password];
            } catch (Throwable $error) {
                $this->error($team['name'].": ".$error->getMessage()." @ ".basename($error->getFile()).":".$error->getLine());

                return self::FAILURE;
            }
        }
        $this->table(['Role', 'Email', 'Result', 'Password (shown once)'], $rows);

        return self::SUCCESS;
    }
}
