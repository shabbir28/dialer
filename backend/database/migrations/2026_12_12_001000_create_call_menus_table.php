<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // VICIdial's Call Menus (IVR): a prompt, the timing around it and the route of each key a caller presses.
        Schema::create('call_menus', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('organization_id')->constrained();
            $t->string('code', 50);
            $t->string('name', 100);
            $t->unsignedBigInteger('user_group_id')->nullable();
            $t->jsonb('settings');
            $t->jsonb('options');
            $t->unsignedInteger('revision')->default(1);
            $t->timestampsTz();
            $t->unique(['organization_id', 'code']);
            $t->foreign(['organization_id', 'user_group_id'])->references(['organization_id', 'id'])->on('organization_teams');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('call_menus');
    }
};
