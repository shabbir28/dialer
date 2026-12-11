<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * User groups no longer need a branch. A group can now name its campaign, hold its own inbound numbers and say how an
 * incoming call picks the agent. The routing choice is configuration; applying it belongs to the dialer.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE organization_teams ALTER COLUMN branch_id DROP NOT NULL');
        Schema::table('organization_teams', function (Blueprint $table): void {
            $table->foreignId('campaign_id')->nullable()->constrained('campaigns')->nullOnDelete();
            $table->boolean('active')->default(true);
            $table->string('call_routing', 24)->default('longest_idle');
            $table->jsonb('did_ids')->default('[]');
        });
        DB::statement('CREATE UNIQUE INDEX organization_teams_unbranched_name ON organization_teams (organization_id, lower(name)) WHERE branch_id IS NULL');
    }

    public function down(): void
    {
        if (DB::table('organization_teams')->whereNull('branch_id')->exists()
            || DB::table('organization_teams')->whereNotNull('campaign_id')->exists()
            || DB::table('organization_teams')->whereJsonLength('did_ids', '>', 0)->exists()) {
            throw new RuntimeException('Group data must be retained. Restore the prior application release without rolling back this migration.');
        }
        DB::statement('DROP INDEX IF EXISTS organization_teams_unbranched_name');
        Schema::table('organization_teams', fn (Blueprint $table) => $table->dropConstrainedForeignId('campaign_id'));
        Schema::table('organization_teams', fn (Blueprint $table) => $table->dropColumn(['active', 'call_routing', 'did_ids']));
        DB::statement('ALTER TABLE organization_teams ALTER COLUMN branch_id SET NOT NULL');
    }
};
