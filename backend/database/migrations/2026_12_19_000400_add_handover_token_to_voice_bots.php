<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voice_bots', function (Blueprint $table): void {
            // SHA-256 of the hand-over token. The token itself is shown once, when it is created.
            $table->string('token_hash', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('voice_bots', function (Blueprint $table): void {
            $table->dropColumn('token_hash');
        });
    }
};
