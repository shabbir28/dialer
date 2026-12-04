<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('requested_callbacks', function (Blueprint $t): void {
            $t->id(); $t->foreignId('organization_id')->constrained(); $t->unsignedBigInteger('list_id'); $t->string('subject_ref',80);
            $t->foreign(['organization_id','list_id'])->references(['organization_id','id'])->on('lead_lists');
            $t->foreign(['list_id','subject_ref'])->references(['list_id','subject_ref'])->on('lead_records');
            $t->timestampTz('requested_at'); $t->string('timezone',64); $t->timestampTz('cancelled_at')->nullable();
            $t->index(['organization_id','requested_at','id']);
        });
        Schema::create('disposition_categories', function (Blueprint $t): void {
            $t->id(); $t->foreignId('organization_id')->constrained(); $t->string('name',80);
            $t->enum('effect',['none','opt_out']); $t->unique(['organization_id','name']); $t->unique(['organization_id','id']);
        });
        Schema::create('call_dispositions', function (Blueprint $t): void {
            $t->id(); $t->foreignId('organization_id')->constrained(); $t->unsignedBigInteger('list_id'); $t->string('subject_ref',80);
            $t->unsignedBigInteger('call_id'); $t->unsignedBigInteger('category_id'); $t->timestampTz('recorded_at');
            $t->foreign(['organization_id','list_id'])->references(['organization_id','id'])->on('lead_lists');
            $t->foreign(['list_id','subject_ref'])->references(['list_id','subject_ref'])->on('lead_records');
            $t->foreign(['organization_id','call_id'])->references(['organization_id','id'])->on('call_records');
            $t->foreign(['organization_id','category_id'])->references(['organization_id','id'])->on('disposition_categories');
            $t->unique(['call_id','category_id','list_id','subject_ref']); $t->index(['organization_id','id']);
        });
    }
};
