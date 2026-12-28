<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('amd_setup_checks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('step', 32);
            $table->boolean('ok');
            // The HTTP status the AMDY service answered with (0 when it could not be reached); null for steps with no HTTP call.
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('message', 300);
            $table->string('result', 120)->nullable();
            $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('checked_at');
            $table->unique(['organization_id', 'step']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('amd_setup_checks');
    }
};
