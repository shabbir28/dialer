<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** VICIdial-style user levels (1-9) stored per user, reversible suspension, and a sign-in history. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->smallInteger('user_level')->nullable();
            $table->timestampTz('suspended_at')->nullable();
        });
        DB::statement('alter table users add constraint users_user_level_range check (user_level is null or user_level between 1 and 9)');
        Schema::create('login_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('outcome', 24);
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('login_events');
        DB::statement('alter table users drop constraint if exists users_user_level_range');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['user_level', 'suspended_at']));
    }
};
