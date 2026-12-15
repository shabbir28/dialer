<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaign_dids', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('campaigns')->cascadeOnDelete();
            $table->string('did', 15);
            $table->string('scope', 10);
            $table->timestampsTz();
            $table->unique(['organization_id', 'did']);
        });
        DB::statement("ALTER TABLE campaign_dids ADD CONSTRAINT campaign_dids_scope_check CHECK ((scope = 'campaign' AND campaign_id IS NOT NULL) OR (scope = 'inbound' AND campaign_id IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_dids');
    }
};
