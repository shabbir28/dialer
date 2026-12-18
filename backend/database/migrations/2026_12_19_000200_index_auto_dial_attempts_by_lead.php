<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The dialer checks every candidate lead's earlier attempts; without this index each check read the whole attempts table. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create index if not exists auto_dial_attempts_lead_record_id_outcome_created_at_index on auto_dial_attempts (lead_record_id, outcome, created_at)');
        DB::statement('create index if not exists auto_dial_attempts_org_outcome_created_at_index on auto_dial_attempts (organization_id, outcome, created_at)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists auto_dial_attempts_lead_record_id_outcome_created_at_index');
        DB::statement('drop index if exists auto_dial_attempts_org_outcome_created_at_index');
    }
};
