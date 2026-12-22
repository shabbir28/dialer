<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An agent account made under Users is also listed under Manage Agents. The registration remembers its account
 * (user_id) so the list can show the agent's campaign, user group and extension. Existing agent accounts are added
 * once; the insert is idempotent.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('agent_registrations', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->index(['organization_id', 'user_id']);
        });
        DB::statement(<<<'SQL'
            INSERT INTO agent_registrations (organization_id, name, provider_id, state, user_id)
            SELECT m.organization_id, left(u.name, 100), 'mock:' || m.organization_id || ':user-' || u.id, 'unknown', u.id
            FROM organization_memberships m
            JOIN users u ON u.id = m.user_id
            WHERE u.platform_role = 'agent' AND u.deleted_at IS NULL
            ON CONFLICT (organization_id, provider_id) DO NOTHING
            SQL);
    }

    public function down(): void
    {
        Schema::table('agent_registrations', function (Blueprint $table): void {
            $table->dropIndex(['organization_id', 'user_id']);
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
