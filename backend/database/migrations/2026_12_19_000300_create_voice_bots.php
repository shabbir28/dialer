<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voice_bots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            // The address the bot calls from (an IP address or a CIDR range): the call server accepts the bot from there only.
            $table->string('ip', 64);
            // The number the bot answers on. Optional: a bot without one is registered but does not take any campaign's calls.
            $table->string('did', 20)->nullable();
            $table->foreignId('campaign_id')->nullable()->constrained('campaigns')->nullOnDelete();
            $table->boolean('active')->default(false);
            $table->timestampsTz();
            $table->unique(['organization_id', 'name']);
            $table->index(['organization_id', 'campaign_id', 'active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_bots');
    }
};
