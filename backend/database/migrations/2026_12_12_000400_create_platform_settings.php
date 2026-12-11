<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Platform-wide system settings. Only changed values are stored; everything else reads its catalog default.
        Schema::create('platform_settings', function (Blueprint $table): void {
            $table->string('key', 80)->primary();
            $table->text('value')->nullable();
            $table->boolean('secret')->default(false);
            $table->foreignId('updated_by')->nullable()->constrained('users');
            $table->timestampTz('updated_at')->useCurrent();
        });
        Schema::create('platform_settings_meta', function (Blueprint $table): void {
            $table->unsignedSmallInteger('id')->primary();
            $table->unsignedInteger('revision')->default(1);
        });
        DB::table('platform_settings_meta')->insert(['id' => 1, 'revision' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_settings_meta');
        Schema::dropIfExists('platform_settings');
    }
};
