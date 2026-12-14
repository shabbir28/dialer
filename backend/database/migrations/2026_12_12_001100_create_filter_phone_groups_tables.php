<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // VICIdial's Filter Phone Groups: a named set of caller numbers a DID can allow or filter on.
        Schema::create('filter_phone_groups', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('organization_id')->constrained();
            $t->string('code', 20);
            $t->string('name', 40);
            $t->string('description', 100)->nullable();
            $t->unsignedBigInteger('user_group_id')->nullable();
            $t->unsignedInteger('revision')->default(1);
            $t->timestampsTz();
            $t->unique(['organization_id', 'code']);
            $t->foreign(['organization_id', 'user_group_id'])->references(['organization_id', 'id'])->on('organization_teams');
        });
        Schema::create('filter_phone_numbers', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('filter_phone_group_id')->constrained('filter_phone_groups')->cascadeOnDelete();
            $t->string('number', 20);
            $t->timestampTz('created_at')->nullable();
            $t->unique(['filter_phone_group_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('filter_phone_numbers');
        Schema::dropIfExists('filter_phone_groups');
    }
};
