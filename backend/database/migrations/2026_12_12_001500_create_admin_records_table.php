<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** VICIdial's Admin screens (Phones, Carriers, Servers, System Settings): stored settings. Nothing here is pushed to Asterisk. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations');
            $table->string('kind', 10);
            $table->string('code', 100);
            $table->string('name', 255)->nullable();
            $table->unsignedBigInteger('user_group_id')->nullable();
            $table->jsonb('settings');
            $table->text('secrets')->nullable();   // encrypted JSON of the secret settings; never returned
            $table->unsignedInteger('revision')->default(1);
            $table->timestampsTz();
            $table->unique(['organization_id', 'kind', 'code']);
            $table->foreign(['organization_id', 'user_group_id'])->references(['organization_id', 'id'])->on('organization_teams');
        });
        DB::statement("alter table admin_records add constraint admin_records_kind_check check (kind in ('phone','carrier','server','system'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_records');
    }
};
