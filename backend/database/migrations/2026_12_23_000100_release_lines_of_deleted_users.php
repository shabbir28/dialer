<?php

declare(strict_types=1);

use App\Modules\Carriers\ReleaseUserLines;
use Illuminate\Database\Migrations\Migration;

/** Accounts deleted before the delete released their phone lines still hold an extension, outbound number and inbound routes: give those back. */
return new class extends Migration
{
    public function up(): void
    {
        ReleaseUserLines::forUser(null);
    }

    public function down(): void
    {
    }
};
