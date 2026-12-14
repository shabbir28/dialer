<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** More VICIdial Admin screens (shifts, templates, conferences, screen labels and colors, statuses, groups, voicemail, music on hold, containers, IP lists). */
return new class extends Migration
{
    private const KINDS = ['phone', 'carrier', 'server', 'system', 'shift', 'template', 'conference', 'screen_label', 'screen_color', 'system_status', 'status_group', 'cid_group', 'voicemail', 'moh', 'vm_group', 'setting_container', 'ip_list', 'queue_group'];

    public function up(): void
    {
        DB::statement('alter table admin_records drop constraint admin_records_kind_check');
        DB::statement('alter table admin_records alter column kind type varchar(30)');
        DB::statement("alter table admin_records add constraint admin_records_kind_check check (kind in ('".implode("','", self::KINDS)."'))");
    }

    public function down(): void
    {
        DB::table('admin_records')->whereNotIn('kind', ['phone', 'carrier', 'server', 'system'])->delete();
        DB::statement('alter table admin_records drop constraint admin_records_kind_check');
        DB::statement('alter table admin_records alter column kind type varchar(10)');
        DB::statement("alter table admin_records add constraint admin_records_kind_check check (kind in ('phone','carrier','server','system'))");
    }
};
