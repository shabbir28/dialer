<?php

declare(strict_types=1);

namespace App\Modules\Campaigns;

use App\Modules\ConfigurationReview\RegistryRecord;

/** A campaign may belong to one parent campaign as one of its groups; groups have no groups of their own. */
final class Campaign extends RegistryRecord
{
    protected $fillable = ['organization_id', 'code', 'name', 'kind', 'provider_key', 'parent_id'];
    protected $visible = ['id', 'organization_id', 'parent_id', 'code', 'name', 'kind', 'provider_key', 'current_version', 'archived_at'];

    protected function casts(): array
    {
        return [...parent::casts(), 'parent_id' => 'integer'];
    }
}
