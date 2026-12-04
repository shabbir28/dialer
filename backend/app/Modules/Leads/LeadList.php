<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class LeadList extends Model
{
    use SoftDeletes;
    public $timestamps = false;
    protected $fillable = ['name', 'fields'];
    protected $hidden = ['deleted_at'];
    protected function casts(): array
    {
        return ['fields' => 'array'];
    }
}
