<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->setPlatformRoleConstraint("'admin', 'auditor', 'operator', 'agent'");
        Schema::table('organization_teams', function (Blueprint $table): void {
            $table->string('description', 500)->nullable();
            $table->jsonb('dialer_restrictions')->default('[]');
        });
        Schema::table('organization_memberships', function (Blueprint $table): void {
            $table->boolean('agent_paused')->default(false);
        });
    }

    public function down(): void
    {
        if (DB::table('users')->where('platform_role', 'agent')->exists()
            || DB::table('organization_teams')->whereNotNull('description')->exists()
            || DB::table('organization_teams')->whereJsonLength('dialer_restrictions', '>', 0)->exists()
            || DB::table('organization_memberships')->where('agent_paused', true)->exists()) {
            throw new RuntimeException('Agent and group data must be retained. Restore the prior application release without rolling back this migration.');
        }
        Schema::table('organization_memberships', fn (Blueprint $table) => $table->dropColumn('agent_paused'));
        Schema::table('organization_teams', fn (Blueprint $table) => $table->dropColumn(['description', 'dialer_restrictions']));
        $this->setPlatformRoleConstraint("'admin', 'auditor', 'operator'");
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
