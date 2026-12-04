<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Branch extends Model
{
    public $timestamps = false;

    protected $table = "organization_branches";
    protected $fillable = ["name"];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
