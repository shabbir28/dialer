<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * VICIdial keeps a status, a call count and the time of the last call on every lead; its dialer works from them. The leads get
 * the same here (dial_status NEW, NA, B, INCALL, DROP, AA or the agent's disposition code), filled in from the calls made so far.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_records', function (Blueprint $table): void {
            $table->string('dial_status', 32)->default('NEW');
            $table->unsignedInteger('called_count')->default(0);
            $table->timestampTz('last_called_at')->nullable();
            $table->index(['organization_id', 'list_id', 'dial_status'], 'lead_records_dial_status_index');
        });
        // A lead found by the last ten digits of its phone number (an agent's call is saved with the number it dialed).
        DB::statement("create index lead_records_phone10_index on lead_records (organization_id, (right(regexp_replace(coalesce(attributes->>'phone_number', ''), '[^0-9]', '', 'g'), 10)))");

        // The auto dialer's calls so far: how many, the last one, and what the last one ended as.
        DB::statement(<<<'SQL'
            update lead_records r
            set called_count = s.calls, last_called_at = s.last_at,
                dial_status = case s.outcome when 'no_answer' then 'NA' when 'machine' then 'AA' when 'answered' then 'INCALL' else r.dial_status end
            from (
                select distinct on (lead_record_id) lead_record_id, outcome,
                    count(*) over (partition by lead_record_id) as calls,
                    max(created_at) over (partition by lead_record_id) as last_at
                from auto_dial_attempts
                where lead_record_id is not null and outcome <> 'refused'
                order by lead_record_id, id desc
            ) s
            where r.id = s.lead_record_id
            SQL);
        // An agent's call to the lead's number after that: its disposition (or what the call came to) is the lead's status now.
        DB::statement(<<<'SQL'
            update lead_records r
            set dial_status = left(s.status, 32),
                called_count = r.called_count + case when s.direction = 'outbound' then 1 else 0 end,
                last_called_at = greatest(r.last_called_at, s.started_at)
            from (
                select distinct on (c.organization_id, right(regexp_replace(c.number, '[^0-9]', '', 'g'), 10))
                    c.organization_id, right(regexp_replace(c.number, '[^0-9]', '', 'g'), 10) as phone, c.direction, c.started_at,
                    upper(coalesce(c.disposition_snapshot->>'code', c.disposition,
                        case c.outcome when 'completed' then 'A' when 'cancelled' then 'NA' when 'declined' then 'B' else c.outcome end)) as status
                from softphone_calls c
                where length(regexp_replace(c.number, '[^0-9]', '', 'g')) >= 7
                order by c.organization_id, right(regexp_replace(c.number, '[^0-9]', '', 'g'), 10), c.started_at desc
            ) s
            where r.organization_id = s.organization_id
              and right(regexp_replace(coalesce(r.attributes->>'phone_number', ''), '[^0-9]', '', 'g'), 10) = s.phone
              and (r.last_called_at is null or s.started_at >= r.last_called_at - interval '5 minutes')
              and (s.direction = 'outbound' or r.dial_status = 'INCALL')
            SQL);
    }

    public function down(): void
    {
        DB::statement('drop index if exists lead_records_phone10_index');
        Schema::table('lead_records', function (Blueprint $table): void {
            $table->dropIndex('lead_records_dial_status_index');
            $table->dropColumn(['dial_status', 'called_count', 'last_called_at']);
        });
    }
};
