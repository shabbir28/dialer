<?php

declare(strict_types=1);

use App\Modules\Identity\TeamRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * User levels now stand for roles: 1 Agent, 2-3 Team Lead, 4 QA, 5 Campaign Admin, 6 Operations Admin, 7 Admin, 8 Super Admin.
 * The old scale was 1-6 agent, 7 Team Lead, 8 Admin, 9 Super Admin. The three working roles are created when missing and
 * the saved levels move to the new scale. Nothing is deleted.
 */
return new class extends Migration {
    public function up(): void
    {
        foreach (TeamRoles::PERMISSIONS as $name => $permissions) {
            $key = mb_strtolower($name);
            if (! DB::table('identity_platform_roles')->where('name_key', $key)->exists()) {
                DB::table('identity_platform_roles')->insert(['name' => $name, 'name_key' => $key, 'permissions' => json_encode($permissions), 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        DB::statement('alter table users drop constraint if exists users_user_level_range');
        $new = 'case when %s between 1 and 6 then 1 when %s = 7 then 2 when %s = 8 then 7 when %s = 9 then 8 else %s end';
        $column = sprintf($new, ...array_fill(0, 5, 'user_level'));
        DB::statement("update users set user_level = $column where user_level is not null");
        $json = sprintf($new, ...array_fill(0, 5, "(vicidial ->> 'user_level')::int"));
        DB::statement("update users set vicidial = jsonb_set(vicidial, '{user_level}', to_jsonb($json)) where jsonb_exists(vicidial, 'user_level') and (vicidial ->> 'user_level') ~ '^[0-9]+$'");
        DB::statement('alter table users add constraint users_user_level_range check (user_level is null or user_level between 1 and 8)');
        // An account that already holds one of the three roles gets that role's level.
        foreach ([4 => 'qa', 5 => 'campaign admin', 6 => 'operations admin'] as $level => $key) {
            DB::table('users')->whereNull('user_level')->whereIn('platform_role_id', DB::table('identity_platform_roles')->where('name_key', $key)->select('id'))->update(['user_level' => $level]);
        }
    }

    public function down(): void
    {
        DB::statement('alter table users drop constraint if exists users_user_level_range');
        $old = 'case when %s = 8 then 9 when %s = 7 then 8 when %s in (2, 3) then 7 when %s in (4, 5, 6) then 4 else %s end';
        DB::statement('update users set user_level = '.sprintf($old, ...array_fill(0, 5, 'user_level')).' where user_level is not null');
        DB::statement('alter table users add constraint users_user_level_range check (user_level is null or user_level between 1 and 9)');
    }
};
