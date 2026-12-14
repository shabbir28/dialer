<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Team Lead: a built-in role that reads the dashboard, live monitoring, users and call history of its own campaigns. */
return new class extends Migration
{
    public function up(): void
    {
        $this->setPlatformRoleConstraint("'admin', 'auditor', 'operator', 'agent', 'team_lead'");
    }

    public function down(): void
    {
        if (DB::table('users')->where('platform_role', 'team_lead')->exists()) {
            throw new RuntimeException('Change every Team Lead to another role before rolling this migration back.');
        }
        $this->setPlatformRoleConstraint("'admin', 'auditor', 'operator', 'agent'");
    }

    private function setPlatformRoleConstraint(string $roles): void
    {
        DB::statement("ALTER TABLE users DROP CONSTRAINT users_platform_role_check,
            ADD CONSTRAINT users_platform_role_check CHECK (
                (platform_role IN ($roles) AND platform_role_id IS NULL)
                OR (platform_role = 'custom' AND platform_role_id IS NOT NULL)
            )");
    }
};
