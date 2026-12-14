<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // VICIdial's In-Groups: the queue an inbound call waits in, with its settings and the agents that take its calls.
        Schema::create('inbound_groups', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('organization_id')->constrained();
            $t->string('code', 20);
            $t->string('name', 30);
            $t->boolean('active')->default(true);
            $t->unsignedBigInteger('user_group_id')->nullable();
            $t->jsonb('settings');
            $t->unsignedInteger('revision')->default(1);
            $t->timestampsTz();
            $t->unique(['organization_id', 'code']);
            $t->foreign(['organization_id', 'user_group_id'])->references(['organization_id', 'id'])->on('organization_teams');
        });
        Schema::create('inbound_group_agents', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('inbound_group_id')->constrained('inbound_groups')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained();
            $t->smallInteger('rank')->default(0);
            $t->unsignedSmallInteger('grade')->default(1);
            $t->unique(['inbound_group_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbound_group_agents');
        Schema::dropIfExists('inbound_groups');
    }
};
