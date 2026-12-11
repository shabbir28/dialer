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
        Schema::create('qc_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('code', 24);
            $table->string('name', 100);
            $table->string('outcome', 8);
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
            $table->unique(['organization_id', 'id']);
        });
        DB::statement("alter table qc_codes add constraint qc_codes_outcome check (outcome in ('pass','fail','review'))");
        DB::statement('create unique index qc_codes_active_code on qc_codes (organization_id, lower(code)) where archived_at is null');

        Schema::create('qa_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('recording_id');
            $table->unsignedBigInteger('template_id');
            $table->foreign(['organization_id', 'recording_id'])->references(['organization_id', 'id'])->on('recording_metadata');
            $table->foreign(['organization_id', 'template_id'])->references(['organization_id', 'id'])->on('qa_templates');
            $table->foreignId('assigned_to')->constrained('users');
            $table->foreignId('agent_user_id')->nullable()->constrained('users');
            $table->string('state', 12)->default('assigned');
            $table->foreignId('evaluation_id')->nullable()->constrained('qa_evaluations');
            $table->unsignedBigInteger('qc_code_id')->nullable();
            $table->foreign(['organization_id', 'qc_code_id'])->references(['organization_id', 'id'])->on('qc_codes');
            $table->foreignId('approved_by')->nullable()->constrained('users');
            $table->string('dispute_reason', 1000)->nullable();
            $table->string('resolution', 12)->nullable();
            $table->timestampTz('submitted_at')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampTz('acknowledged_at')->nullable();
            $table->timestampTz('disputed_at')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'state']);
            $table->index(['organization_id', 'assigned_to', 'state']);
            $table->index(['organization_id', 'agent_user_id', 'state']);
        });
        DB::statement("alter table qa_reviews add constraint qa_reviews_state check (state in ('assigned','submitted','approved','acknowledged','disputed','closed'))");
        DB::statement("alter table qa_reviews add constraint qa_reviews_resolution check (resolution is null or resolution in ('upheld','overturned'))");
        // A recording is reviewed once per template at a time; finished reviews do not block a new one.
        DB::statement("create unique index qa_reviews_one_open on qa_reviews (organization_id, recording_id, template_id) where state not in ('acknowledged','closed')");

        Schema::create('qa_review_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('review_id')->constrained('qa_reviews')->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users');
            $table->string('action', 24);
            $table->string('from_state', 12)->nullable();
            $table->string('to_state', 12)->nullable();
            $table->string('note', 1000)->nullable();
            $table->boolean('shared')->default(false);
            $table->timestampTz('created_at');
            $table->index(['review_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qa_review_events');
        Schema::dropIfExists('qa_reviews');
        Schema::dropIfExists('qc_codes');
    }
};
