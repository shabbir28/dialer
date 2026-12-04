<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('recording_metadata', function (Blueprint $t): void {
            $t->id(); $t->foreignId('organization_id')->constrained(); $t->unsignedBigInteger('call_id');
            $t->foreign(['organization_id','call_id'])->references(['organization_id','id'])->on('call_records');
            $t->string('label',100); $t->string('subject_ref',80); $t->string('storage_ref',64); $t->timestampTz('retain_until');
            $t->unique(['organization_id','id']); $t->index(['organization_id','retain_until']);
        });
        Schema::create('qa_templates', function (Blueprint $t): void {
            $t->id(); $t->foreignId('organization_id')->constrained(); $t->string('name',80); $t->jsonb('criteria');
            $t->unique(['organization_id','name']); $t->unique(['organization_id','id']);
        });
        Schema::create('recording_access_grants', function (Blueprint $t): void {
            $t->uuid('id')->primary(); $t->foreignId('recording_id')->constrained('recording_metadata');
            $t->foreignId('user_id')->constrained(); $t->timestampTz('expires_at'); $t->timestampTz('used_at')->nullable();
        });
        Schema::create('qa_evaluations', function (Blueprint $t): void {
            $t->id(); $t->foreignId('organization_id')->constrained(); $t->unsignedBigInteger('recording_id'); $t->unsignedBigInteger('template_id');
            $t->foreign(['organization_id','recording_id'])->references(['organization_id','id'])->on('recording_metadata');
            $t->foreign(['organization_id','template_id'])->references(['organization_id','id'])->on('qa_templates');
            $t->foreignId('reviewer_id')->constrained('users'); $t->integer('revision'); $t->jsonb('scores'); $t->timestampTz('created_at');
            $t->unique(['recording_id','template_id','reviewer_id','revision'], 'qa_revision_unique');
        });
    }
};
