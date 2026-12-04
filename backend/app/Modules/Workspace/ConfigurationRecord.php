<?php

declare(strict_types=1);

namespace App\Modules\Workspace;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class ConfigurationRecord extends Model
{
    use SoftDeletes;

    protected $fillable = ['name', 'fields'];
    protected $visible = ['id', 'name', 'fields', 'version'];
    protected $casts = ['fields' => 'array', 'version' => 'integer'];
}
