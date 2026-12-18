<?php

declare(strict_types=1);

namespace App\Modules\Identity;

/** The three working roles that sit between Team Lead and Admin on the user levels: QA (4), Campaign Admin (5) and Operations Admin (6). */
final class TeamRoles
{
    /** @var array<string, list<string>> role name => permissions */
    public const PERMISSIONS = [
        'Campaign Admin' => ['organizations.read', 'campaigns.read', 'campaigns.manage', 'leads.read', 'leads.manage', 'dialing.read', 'dialing.manage',
            'callbacks.read', 'callbacks.manage', 'compliance.read', 'agents.read', 'calls.read', 'monitoring.read', 'reports.read', 'identity.users.read',
            'carriers.read'],   // carriers.read: the campaign screens list the trunks a number can use
        'Operations Admin' => ['organizations.read', 'agents.read', 'agents.manage', 'calls.read', 'calls.manage', 'inbound.read', 'inbound.manage',
            'routing.read', 'routing.manage', 'monitoring.read', 'monitoring.manage', 'monitoring.listen', 'campaigns.read', 'dialing.read', 'callbacks.read', 'reports.read',
            'recordings.read', 'carriers.read', 'identity.users.read', 'identity.users.suspend', 'identity.sessions.revoke'],
        'QA' => ['organizations.read', 'qa.review', 'recordings.read', 'calls.read', 'agents.read', 'campaigns.read', 'reports.read'],
    ];
}
