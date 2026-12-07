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
            "teams.store", "key.teams.store" => ["name" => $name, "branch_id" => ["required", ...$id]],
            "teams.update", "key.teams.update" => [
                "name" => ["required_without:branch_id", "string", "max:100"],
                "branch_id" => ["sometimes", ...$id],
            ],
            "memberships.store", "key.memberships.store" => ["user_id" => ["required", ...$id], "role" => $role, "team_id" => $team],
            "memberships.update", "key.memberships.update" => ["role" => ["sometimes", ...$role], "team_id" => $team],
            "settings.store" => [
                "expected_version" => ["required", "integer", "min:0"],
                "timezone" => ["required", "timezone:all", "max:64"],
                "week_start" => ["required", Rule::in(["monday", "sunday"])],
            ],
            default => [],
        };
    }
}
