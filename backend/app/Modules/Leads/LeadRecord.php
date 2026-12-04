<?php

declare(strict_types=1);

namespace App\Modules\Leads;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class LeadRecord extends Model
{
    use SoftDeletes;
    public $timestamps = false;
    protected $fillable = ['subject_ref', 'attributes', 'provenance'];
    protected $hidden = ['deleted_at'];
    protected function casts(): array
    {
        return ['attributes' => 'object'];
    }
}
