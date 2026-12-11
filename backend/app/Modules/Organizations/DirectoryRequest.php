<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

use App\Modules\Foundation\Http\ApiRequest;
use Illuminate\Validation\Rule;

final class DirectoryRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $name = ["required", "string", "max:100"];
        $role = ["required", Rule::in(["owner", "manager", "viewer"])];
        $id = ["integer", "min:1"];
        $team = ["sometimes", "nullable", ...$id];
        $group = [
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'dialer_restrictions' => ['sometimes', 'array', 'list', 'max:'.count(DialerRestrictions::KEYS)],
            'dialer_restrictions.*' => ['required', 'string', 'distinct:strict', Rule::in(DialerRestrictions::KEYS)],
            'campaign_id' => ['sometimes', 'nullable', 'integer:strict', 'min:1'],
            'active' => ['sometimes', 'boolean:strict'],
            'call_routing' => ['sometimes', Rule::in(array_keys(TeamAssignments::ROUTING))],
            'did_ids' => ['sometimes', 'array', 'list', 'max:100'],
            'did_ids.*' => ['integer:strict', 'min:1', 'distinct:strict'],
        ];
        return match ($this->route()->getName()) {
            "organizations.index",
            "branches.index",
            "teams.index",
            "key.teams.index",
            "key.memberships.index",
            "memberships.index",
            "settings.history"
                => self::paginationRules(),
            "organizations.store", "organizations.update", "branches.store", "branches.update" => [
                "name" => $name,
            ],
            'teams.store' => ['name' => $name, 'branch_id' => ['sometimes', 'nullable', ...$id]] + $group,
            'teams.update' => ['name' => ['sometimes', ...$name], 'branch_id' => ['sometimes', 'nullable', ...$id]] + $group,
            'key.teams.store' => ['name' => $name, 'branch_id' => ['required', ...$id]],
            'key.teams.update' => [
                "name" => ["required_without:branch_id", "string", "max:100"],
                "branch_id" => ["sometimes", ...$id],
            ],
            "memberships.store", "key.memberships.store" => ["user_id" => ["required", ...$id], "role" => $role, "team_id" => $team],
            "memberships.update", "key.memberships.update" => ["role" => ["sometimes", ...$role], "team_id" => $team],
            'memberships.agent-group' => ['team_id' => ['present', 'nullable', 'integer:strict', 'min:1']],
            "settings.store" => [
                "expected_version" => ["required", "integer", "min:0"],
                "timezone" => ["required", "timezone:all", "max:64"],
                "week_start" => ["required", Rule::in(["monday", "sunday"])],
            ],
            default => [],
        };
    }
}
