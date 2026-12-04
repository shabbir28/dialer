<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('campaign_version_options', function (Blueprint $table): void {
            $table->foreignId('version_id')->primary()->constrained('campaign_configuration_versions');
            $table->jsonb('options');
        });
    }
};
