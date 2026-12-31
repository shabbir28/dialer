<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ip_access_policies', function (Blueprint $table): void {
            // The secret of the access link (/access/<token>): a super admin who signs in there from a network outside the allowlist
            // adds that network. Null: no link.
            $table->string('portal_token', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ip_access_policies', fn (Blueprint $table) => $table->dropColumn('portal_token'));
    }
};
