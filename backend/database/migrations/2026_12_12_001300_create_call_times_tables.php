<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // VICIdial's Call Times and State Call Times: when calling is allowed, per day, in the lead's local time.
        Schema::create('call_times', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('organization_id')->constrained();
            $t->string('kind', 5);
            $t->string('code', 10);
            $t->string('state', 2)->nullable();
            $t->string('name', 30);
            $t->string('comments', 255)->nullable();
            $t->unsignedBigInteger('user_group_id')->nullable();
            $t->unsignedSmallInteger('default_start')->default(900);
            $t->unsignedSmallInteger('default_stop')->default(2100);
            $t->string('default_afterhours', 100)->nullable();
            $t->jsonb('days');
            $t->jsonb('state_rules');
            $t->jsonb('holiday_rules');
            $t->unsignedInteger('revision')->default(1);
            $t->timestampsTz();
            $t->unique(['organization_id', 'kind', 'code']);
            $t->foreign(['organization_id', 'user_group_id'])->references(['organization_id', 'id'])->on('organization_teams');
        });
        Schema::create('call_time_holidays', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('organization_id')->constrained();
            $t->string('code', 30);
            $t->string('name', 100);
            $t->string('comments', 255)->nullable();
            $t->date('holiday_date');
            $t->string('status', 8)->default('ACTIVE');
            $t->unsignedSmallInteger('start_time')->default(0);
            $t->unsignedSmallInteger('stop_time')->default(0);
            $t->string('afterhours', 100)->nullable();
            $t->unsignedBigInteger('user_group_id')->nullable();
            $t->unsignedInteger('revision')->default(1);
            $t->timestampsTz();
            $t->unique(['organization_id', 'code']);
            $t->foreign(['organization_id', 'user_group_id'])->references(['organization_id', 'id'])->on('organization_teams');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('call_time_holidays');
        Schema::dropIfExists('call_times');
    }
};
