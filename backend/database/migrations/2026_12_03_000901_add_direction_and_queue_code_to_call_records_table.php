<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table("call_records", function (Blueprint $table): void {
            $table->string("direction", 12)->default("unknown");
            $table->string("queue_code", 48)->nullable();
        });
    }
    public function down(): void
    {
        Schema::table(
            "call_records",
            fn(Blueprint $table) => $table->dropColumn(["direction", "queue_code"]),
        );
    }
};
