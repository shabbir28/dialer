<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('softphone_calls', fn (Blueprint $table) => $table->jsonb('disposition_snapshot')->nullable());
    }

    public function down(): void
    {
        Schema::table('softphone_calls', fn (Blueprint $table) => $table->dropColumn('disposition_snapshot'));
    }
};
