<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ip_access_policies', function (Blueprint $table): void {
            $table->smallInteger('id')->primary();
            $table->boolean('enabled');
            $table->jsonb('addresses');
            $table->integer('revision');
        });
        DB::table('ip_access_policies')->insert(['id' => 1, 'enabled' => false, 'addresses' => '[]', 'revision' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('ip_access_policies');
    }
};
