<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('lead_lists', function (Blueprint $t): void {
            $t->id(); $t->foreignId('organization_id')->constrained(); $t->string('name', 100);
            $t->jsonb('fields'); $t->softDeletesTz();
            $t->unique(['organization_id','name']); $t->unique(['organization_id','id']);
        });
        Schema::create('lead_records', function (Blueprint $t): void {
            $t->id(); $t->foreignId('organization_id')->constrained(); $t->unsignedBigInteger('list_id');
            $t->string('subject_ref', 80); $t->jsonb('attributes'); $t->string('provenance', 32); $t->softDeletesTz();
            $t->foreign(['organization_id','list_id'])->references(['organization_id','id'])->on('lead_lists');
            $t->unique(['list_id','subject_ref']); $t->index(['organization_id','subject_ref']);
        });
        Schema::create('lead_import_reviews', function (Blueprint $t): void {
            $t->id(); $t->foreignId('list_id')->constrained('lead_lists'); $t->foreignId('user_id')->constrained('users');
            $t->integer('accepted'); $t->integer('duplicates'); $t->jsonb('quarantined'); $t->timestampTz('reviewed_at');
        });
    }
};
