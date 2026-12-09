<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The customer's number (E.164, as reported by the provider) and which party ended the call.
 * Both are nullable: older records and providers that do not report them stay valid.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('call_records', function (Blueprint $table): void {
            $table->string('customer_number', 16)->nullable();
            $table->string('hangup_party', 12)->nullable();
        });
        DB::statement("ALTER TABLE call_records ADD CONSTRAINT call_records_hangup_party_check CHECK (hangup_party IS NULL OR hangup_party IN ('agent', 'customer', 'system'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE call_records DROP CONSTRAINT IF EXISTS call_records_hangup_party_check');
        Schema::table('call_records', fn (Blueprint $table) => $table->dropColumn(['customer_number', 'hangup_party']));
    }
};
