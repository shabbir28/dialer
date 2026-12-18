<?php

declare(strict_types=1);

use App\Modules\Leads\LeadStateRepair;
use Illuminate\Database\Migrations\Migration;

/** Leads loaded with a state that is not a state (for example the heading "State" in every row) get the state of their area code. */
return new class extends Migration
{
    public function up(): void
    {
        LeadStateRepair::run();
    }
};
