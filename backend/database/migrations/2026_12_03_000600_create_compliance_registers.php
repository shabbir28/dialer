<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('consent_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('subject_ref', 80);
            $table->string('scope', 32);
            $table->string('source', 32);
            $table->string('evidence_ref', 80);
            $table->timestampTz('granted_at');
            $table->timestampTz('expires_at');
            $table->timestampTz('retention_review_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->unique(['organization_id', 'evidence_ref']);
            $table->index(['organization_id', 'subject_ref', 'scope', 'granted_at']);
        });

        Schema::create('contact_suppressions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('subject_ref', 80);
            $table->string('source', 32);
            $table->timestampTz('recorded_at');
            $table->unique(['organization_id', 'subject_ref']);
        });
    }
};
