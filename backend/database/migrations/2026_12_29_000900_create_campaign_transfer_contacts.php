<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Named phone numbers a campaign or user group may transfer calls to (from the Transfer page's "Add transfer"). The web
 * phone lists them so an agent picks a name instead of typing the number. This is a stored setting; it does not change any
 * provider or dialplan state.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('campaign_transfer_contacts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations');
            $table->foreignId('campaign_id')->constrained('campaigns');
            $table->string('name', 60);
            $table->string('number', 24);
            $table->unsignedSmallInteger('position')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestampsTz();
            $table->unique(['organization_id', 'campaign_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_transfer_contacts');
    }
};
