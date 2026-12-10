<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which campaigns a member may see inside an organization. A member without any row sees no campaign
 * data; Super Admin is not restricted. Assigning a campaign also covers all of its groups.
 *
 * Existing members keep working after this release: every member who is not a Super Admin is assigned the
 * live top-level campaigns of the workspaces they already belong to. Administrators can narrow access afterwards.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('campaign_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('campaign_id')->constrained('campaigns');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['user_id', 'campaign_id']);
            $table->index(['organization_id', 'user_id']);
        });
        $this->backfill();
    }

    /** Idempotent: safe to run again; it only adds missing rows. Super Admin ('admin' in storage) is never restricted. */
    public function backfill(): int
    {
        return DB::affectingStatement(<<<'SQL'
            INSERT INTO campaign_assignments (organization_id, user_id, campaign_id, created_at)
            SELECT m.organization_id, m.user_id, c.id, now()
            FROM organization_memberships m
            JOIN users u ON u.id = m.user_id
            JOIN campaigns c ON c.organization_id = m.organization_id
            WHERE u.platform_role <> 'admin' AND c.archived_at IS NULL AND c.parent_id IS NULL
            ON CONFLICT (user_id, campaign_id) DO NOTHING
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_assignments');
    }
};
