<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Operations Admin may listen to an agent's live call (Team Lead, Admin and Super Admin get it from their built-in role). */
return new class extends Migration
{
    public function up(): void
    {
        $role = DB::table('identity_platform_roles')->where('name_key', 'operations admin')->first();
        if ($role === null) {
            return;
        }
        $permissions = json_decode((string) $role->permissions, true) ?: [];
        if (! in_array('monitoring.listen', $permissions, true)) {
            $permissions[] = 'monitoring.listen';
            DB::table('identity_platform_roles')->where('id', $role->id)->update(['permissions' => json_encode(array_values($permissions)), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        $role = DB::table('identity_platform_roles')->where('name_key', 'operations admin')->first();
        if ($role === null) {
            return;
        }
        $permissions = array_values(array_diff(json_decode((string) $role->permissions, true) ?: [], ['monitoring.listen']));
        DB::table('identity_platform_roles')->where('id', $role->id)->update(['permissions' => json_encode($permissions), 'updated_at' => now()]);
    }
};
