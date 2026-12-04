<?php

declare(strict_types=1);

namespace App\Modules\ConfigurationReview;

use Illuminate\Database\Eloquent\Model;

abstract class RegistryRecord extends Model
{
    protected $fillable = ['organization_id', 'code', 'name', 'kind', 'provider_key'];
    protected $visible = ['id', 'organization_id', 'code', 'name', 'kind', 'provider_key', 'current_version', 'archived_at'];

    protected function casts(): array
    {
        return ['archived_at' => 'immutable_datetime', 'current_version' => 'integer'];
    }
}
