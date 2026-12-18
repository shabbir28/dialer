<?php

declare(strict_types=1);

namespace App\Modules\Identity;

/**
 * The permissions an administrator may put into a custom platform role. Anything not listed here can never be
 * granted to a custom role: user and role management, settings, system, security, billing and integrations stay
 * with the built-in roles, so a custom role cannot be used to climb to administrator power.
 */
final class PermissionCatalog
{
    /** Read access, one per data area. */
    private const READ = [
        'agents' => 'Agents', 'leads' => 'Leads', 'campaigns' => 'Campaigns', 'calls' => 'Calls and call history', 'inbound' => 'Inbound',
        'routing' => 'Routing', 'dialing' => 'Dialing', 'callbacks' => 'Callbacks', 'monitoring' => 'Live monitoring',
        'reports' => 'Reports', 'recordings' => 'Recordings', 'compliance' => 'Compliance lists', 'carriers' => 'Carriers',
        'organizations' => 'Workspaces and groups',
    ];

    /** Day-to-day operational areas where a custom role may also change records. */
    private const MANAGE = ['agents', 'leads', 'campaigns', 'calls', 'inbound', 'routing', 'dialing', 'callbacks', 'monitoring'];

    /** Granular account actions, separate from full user management. */
    private const ACCOUNT = [
        'identity.users.read' => ['Users: view the list and details', false],
        'identity.users.suspend' => ['Users: suspend and resume accounts', true],
        'identity.users.reset_two_factor' => ['Users: reset two-factor authentication', true],
        'identity.sessions.revoke' => ['Users: end sessions', true],
        'identity.audit.read' => ['Admin change log: read', true],
        'qa.review' => ['Quality assurance: review calls', false],
        'monitoring.listen' => ['Live monitoring: listen to an agent\'s call', true],
    ];

    /** @return list<array{key: string, label: string, group: string, sensitive: bool}> */
    public static function all(): array
    {
        $items = [];
        foreach (self::READ as $domain => $label) {
            $items[] = ['key' => $domain.'.read', 'label' => $label.': view', 'group' => 'Data', 'sensitive' => in_array($domain, ['recordings', 'compliance', 'carriers'], true)];
        }
        foreach (self::MANAGE as $domain) {
            $items[] = ['key' => $domain.'.manage', 'label' => self::READ[$domain].': change', 'group' => 'Data', 'sensitive' => false];
        }
        foreach (self::ACCOUNT as $key => [$label, $sensitive]) {
            $items[] = ['key' => $key, 'label' => $label, 'group' => str_starts_with($key, 'identity') ? 'Accounts and security' : 'Quality', 'sensitive' => $sensitive];
        }

        return $items;
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_column(self::all(), 'key');
    }

    public static function grantable(string $permission): bool
    {
        return in_array($permission, self::keys(), true);
    }
}
