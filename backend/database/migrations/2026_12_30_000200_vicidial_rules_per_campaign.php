<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_dialer_settings', function (Blueprint $table): void {
            // Off: the auto dialer works as before. On: it follows the campaign's VICIdial settings, starting with routing its
            // answered calls to that campaign's own agents only (queue org<N>a<campaign>).
            $table->boolean('vicidial_rules')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('campaign_dialer_settings', fn (Blueprint $table) => $table->dropColumn('vicidial_rules'));
    }
};
