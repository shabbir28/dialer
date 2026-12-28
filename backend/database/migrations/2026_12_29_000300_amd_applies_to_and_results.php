<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_dialer_settings', function (Blueprint $table): void {
            // Which calls the campaign's AMD listens to: auto (the dialer's calls), manual (agent-dialed calls) or both.
            $table->string('amd_calls', 8)->default('auto');
        });
        // What AMD decided on recent calls, so the AMD screen can show it while the feature is being tested. Only the last four digits of the number.
        Schema::create('amd_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('campaign_id')->nullable();
            $table->string('kind', 8);
            $table->string('status', 12);
            $table->string('cause', 40)->nullable();
            $table->string('number_tail', 4)->nullable();
            $table->timestampTz('created_at');
            $table->index(['organization_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('amd_results');
        Schema::table('campaign_dialer_settings', fn (Blueprint $table) => $table->dropColumn('amd_calls'));
    }
};
