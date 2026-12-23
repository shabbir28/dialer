<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How a call that rings the person's extension is handled on their web phone: "direct" connects it at once (no Accept or Reject),
 * "ring" rings first and waits for Accept or Reject. People who exist today keep ringing first; everyone added from now on connects directly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->string('inbound_answer', 8)->default('direct'));
        DB::table('users')->update(['inbound_answer' => 'ring']);
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('inbound_answer'));
    }
};
