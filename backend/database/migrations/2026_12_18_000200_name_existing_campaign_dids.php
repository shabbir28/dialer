<?php

declare(strict_types=1);

use App\Modules\Campaigns\CampaignDidNames;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** Numbers added before they had names get one (their DID description or their campaign's name). */
    public function up(): void
    {
        (new CampaignDidNames())->backfill();
    }

    public function down(): void
    {
    }
};
