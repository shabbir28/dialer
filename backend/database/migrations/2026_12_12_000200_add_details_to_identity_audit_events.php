<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Allowlisted before/after values only (see AuditTrail::clean); never secrets.
        Schema::table('identity_audit_events', function (Blueprint $table): void {
            $table->text('details')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('identity_audit_events', function (Blueprint $table): void {
            $table->dropColumn('details');
        });
    }
};
