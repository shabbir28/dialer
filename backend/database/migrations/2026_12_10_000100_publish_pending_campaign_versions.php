<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Campaigns no longer wait for a second person to approve and publish a saved version: saving applies it.
 * Existing campaigns whose latest saved version was still waiting get that version published, so a campaign
 * saved as Active becomes Active. Campaigns saved as Draft or Paused keep that status.
 */
return new class extends Migration {
    public function up(): void
    {
        $this->backfill();
    }

    /** Idempotent: only touches campaigns whose latest version is not published yet. */
    public function backfill(): int
    {
        $published = DB::affectingStatement(<<<'SQL'
            UPDATE campaign_configuration_versions v
            SET review_state = 'published', reviewer_id = COALESCE(v.reviewer_id, v.author_id),
                approved_at = COALESCE(v.approved_at, now()), published_at = COALESCE(v.published_at, now()), updated_at = now()
            WHERE v.review_state <> 'published'
              AND v.version = (SELECT MAX(x.version) FROM campaign_configuration_versions x WHERE x.registry_id = v.registry_id)
            SQL);
        DB::affectingStatement(<<<'SQL'
            UPDATE campaigns c SET current_version = m.latest
            FROM (SELECT registry_id, MAX(version) AS latest FROM campaign_configuration_versions GROUP BY registry_id) m
            WHERE m.registry_id = c.id AND c.current_version < m.latest
            SQL);

        return $published;
    }

    public function down(): void
    {
        // The earlier review states are not restored.
    }
};
