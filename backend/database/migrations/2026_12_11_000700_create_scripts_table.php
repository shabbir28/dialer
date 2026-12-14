<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // VICIdial's Scripts screen: the text an agent reads during a call, with lead variables written --A--field--B--.
        Schema::create('scripts', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('organization_id')->constrained();
            $t->string('code', 20);
            $t->string('name', 50);
            $t->string('comments', 255)->nullable();
            $t->boolean('active')->default(true);
            $t->unsignedBigInteger('user_group_id')->nullable();
            $t->string('color', 20)->default('white');
            $t->text('text');
            $t->unsignedInteger('revision')->default(1);
            $t->timestampsTz();
            $t->unique(['organization_id', 'code']);
            $t->foreign(['organization_id', 'user_group_id'])->references(['organization_id', 'id'])->on('organization_teams');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scripts');
    }
};
