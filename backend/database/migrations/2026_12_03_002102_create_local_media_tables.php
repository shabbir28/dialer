<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('local_audio_clips', function (Blueprint $table): void {
            $table->foreignId('record_id')->primary()->constrained('configuration_records')->cascadeOnDelete();
            $table->text('pcm_wave');
        });
        Schema::create('soundboard_clip_slots', function (Blueprint $table): void {
            $table->foreignId('board_id')->constrained('configuration_records')->cascadeOnDelete();
            $table->foreignId('clip_id')->constrained('local_audio_clips','record_id')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->primary(['board_id','position']);
            $table->unique(['board_id','clip_id']);
        });
    }
};
