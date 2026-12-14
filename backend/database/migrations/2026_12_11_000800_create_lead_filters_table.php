<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // VICIdial's Filters screen. The filter is a list of conditions on lead fields, never raw SQL.
        Schema::create('lead_filters', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('organization_id')->constrained();
            $t->string('code', 20);
            $t->string('name', 30);
            $t->string('comments', 255)->nullable();
            $t->unsignedBigInteger('user_group_id')->nullable();
            $t->jsonb('rules');
            $t->unsignedInteger('revision')->default(1);
            $t->timestampsTz();
            $t->unique(['organization_id', 'code']);
            $t->foreign(['organization_id', 'user_group_id'])->references(['organization_id', 'id'])->on('organization_teams');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_filters');
    }
};
