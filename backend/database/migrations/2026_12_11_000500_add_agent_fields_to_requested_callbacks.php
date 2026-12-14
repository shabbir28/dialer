<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Agent scheduled callbacks (VICIdial style): who owns it, whether it is for them only, a comment and its state. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('requested_callbacks', function (Blueprint $table): void {
            $table->foreignId('agent_id')->nullable()->constrained('users');
            $table->unsignedBigInteger('campaign_id')->nullable();
            $table->boolean('user_only')->default(false);
            $table->string('comments', 255)->nullable();
            $table->string('status', 10)->default('ACTIVE');
            $table->timestampTz('completed_at')->nullable();
            $table->index(['organization_id', 'status', 'requested_at']);
            $table->index(['agent_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('requested_callbacks', function (Blueprint $table): void {
            $table->dropIndex(['organization_id', 'status', 'requested_at']);
            $table->dropIndex(['agent_id', 'status']);
            $table->dropConstrainedForeignId('agent_id');
            $table->dropColumn(['campaign_id', 'user_only', 'comments', 'status', 'completed_at']);
        });
    }
};
