<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Team extends Model
{
    public $timestamps = false;

    protected $table = "organization_teams";
    protected $fillable = ['name', 'branch_id', 'description', 'dialer_restrictions', 'campaign_id', 'active', 'call_routing', 'did_ids'];
    protected $casts = ['dialer_restrictions' => 'array', 'did_ids' => 'array', 'active' => 'boolean'];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
