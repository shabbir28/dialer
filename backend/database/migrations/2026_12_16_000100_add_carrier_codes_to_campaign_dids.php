<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A number can be allowed from several carrier addresses: the trunk codes are kept as a list. */
    public function up(): void
    {
        Schema::table('campaign_dids', function (Blueprint $table): void {
            $table->jsonb('carrier_codes')->default('[]');
        });
        DB::table('campaign_dids')->whereNotNull('carrier_code')->orderBy('id')->each(
            fn (object $row) => DB::table('campaign_dids')->where('id', $row->id)->update(['carrier_codes' => json_encode([$row->carrier_code], JSON_THROW_ON_ERROR)]));
    }

    public function down(): void
    {
        Schema::table('campaign_dids', fn (Blueprint $table) => $table->dropColumn('carrier_codes'));
    }
};
