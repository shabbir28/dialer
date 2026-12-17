<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A friendly name for a number ("Medicare main line"), shown next to it in the campaign table and the inventories. */
    public function up(): void
    {
        Schema::table('campaign_dids', function (Blueprint $table): void {
            $table->string('name', 80)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('campaign_dids', fn (Blueprint $table) => $table->dropColumn('name'));
    }
};
