<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Team extends Model
{
    public $timestamps = false;

    protected $table = "organization_teams";
    protected $fillable = ["name", "branch_id"];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
