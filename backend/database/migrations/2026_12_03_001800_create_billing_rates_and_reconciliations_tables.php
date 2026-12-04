<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('billing_rates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations');
            $table->foreignId('carrier_id')->constrained('carrier_assets');
            $table->char('currency', 3);
            $table->bigInteger('micros_per_minute');
            $table->timestampTz('effective_at');
            $table->foreignId('author_id')->constrained('users');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['organization_id','carrier_id','currency','effective_at']);
        });
        Schema::create('billing_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations');
            $table->foreignId('carrier_id')->constrained('carrier_assets');
            $table->foreignId('call_id')->constrained('call_records');
            $table->foreignId('rate_id')->nullable()->constrained('billing_rates');
            $table->string('reference', 64);
            $table->char('currency', 3);
            $table->bigInteger('reported_minor');
            $table->integer('reported_seconds');
            $table->bigInteger('expected_minor')->nullable();
            $table->bigInteger('expected_seconds')->nullable();
            $table->bigInteger('difference_minor')->nullable();
            $table->string('status', 24);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['organization_id','carrier_id','reference']);
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('billing_reconciliations');
        Schema::dropIfExists('billing_rates');
    }
};
