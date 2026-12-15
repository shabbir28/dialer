<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** VICIdial Phone Aliases and Group Aliases are Admin records. */
return new class extends Migration
{
    private const KINDS = ['phone', 'carrier', 'server', 'system', 'shift', 'template', 'conference', 'screen_label', 'screen_color', 'system_status', 'status_group', 'cid_group', 'voicemail', 'moh', 'vm_group', 'setting_container', 'ip_list', 'queue_group', 'loader_template'];

    public function up(): void
    {
        DB::statement('alter table admin_records drop constraint admin_records_kind_check');
        DB::statement("alter table admin_records add constraint admin_records_kind_check check (kind in ('".implode("','", [...self::KINDS, 'phone_alias', 'group_alias'])."'))");
    }

    public function down(): void
    {
        DB::table('admin_records')->whereIn('kind', ['phone_alias', 'group_alias'])->delete();
        DB::statement('alter table admin_records drop constraint admin_records_kind_check');
        DB::statement("alter table admin_records add constraint admin_records_kind_check check (kind in ('".implode("','", self::KINDS)."'))");
    }
};
