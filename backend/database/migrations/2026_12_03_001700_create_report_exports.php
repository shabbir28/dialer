<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('report_exports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->date('from_date'); $table->date('to_date'); $table->string('timezone',64);
            $table->enum('state',['pending','ready','denied','expired']); $table->text('aggregate_csv')->nullable();
            $table->uuid('request_id'); $table->timestampTz('expires_at'); $table->timestampTz('created_at');
            $table->index(['organization_id','user_id','id']); $table->index('expires_at');
            $table->unique(['organization_id','user_id','request_id']);
        });
    }
};
