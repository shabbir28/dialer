<?php

declare(strict_types=1);

namespace App\Modules\Compliance;

use Illuminate\Database\Eloquent\Model;

final class Consent extends Model
{
    protected $table = 'consent_records';
    public $timestamps = false;
    protected $fillable = [
        'subject_ref',
        'scope',
        'source',
        'evidence_ref',
        'granted_at',
        'expires_at',
        'retention_review_at',
    ];

    protected function casts(): array
    {
        return [
            'granted_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'retention_review_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }
}
