<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // VICIdial's Remote Agents: a block of agent logins (user_start up to user_start + lines - 1) answered at an external extension.
        Schema::create('remote_agents', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('organization_id')->constrained();
            $t->string('user_start', 9);
            $t->unsignedBigInteger('start_number');
            $t->unsignedSmallInteger('lines');
            $t->string('server', 45)->nullable();
            $t->string('conf_exten', 20);
            $t->string('extension_group', 20)->default('NONE');
            $t->string('status', 10)->default('INACTIVE');
            $t->foreignId('campaign_id')->nullable()->constrained('campaigns');
            $t->boolean('on_hook_agent')->default(false);
            $t->unsignedSmallInteger('on_hook_ring_time')->default(15);
            $t->jsonb('groups');
            $t->unsignedInteger('revision')->default(1);
            $t->timestampsTz();
            $t->unique(['organization_id', 'user_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('remote_agents');
    }
};
