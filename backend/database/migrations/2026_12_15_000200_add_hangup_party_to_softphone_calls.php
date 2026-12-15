<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('softphone_calls', function (Blueprint $table): void {
            $table->string('hangup_party', 12)->nullable();
        });
        DB::statement("ALTER TABLE softphone_calls ADD CONSTRAINT softphone_calls_hangup_party_check CHECK (hangup_party IS NULL OR hangup_party IN ('agent', 'customer'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE softphone_calls DROP CONSTRAINT IF EXISTS softphone_calls_hangup_party_check');
        Schema::table('softphone_calls', fn (Blueprint $table) => $table->dropColumn('hangup_party'));
    }
};
