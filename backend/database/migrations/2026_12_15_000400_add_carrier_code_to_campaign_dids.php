<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_dids', function (Blueprint $table): void {
            $table->string('carrier_code', 48)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('campaign_dids', fn (Blueprint $table) => $table->dropColumn('carrier_code'));
    }
};
