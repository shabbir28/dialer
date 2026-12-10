<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('qa_templates', function (Blueprint $t): void {
            // Both optional: a template without them scores every criterion equally and has no critical criteria.
            $t->jsonb('weights')->nullable();
            $t->jsonb('critical')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('qa_templates', function (Blueprint $t): void {
            $t->dropColumn(['weights', 'critical']);
        });
    }
};
