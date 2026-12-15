<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use Illuminate\Database\Eloquent\Model;

final class SoftphoneCall extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'organization_id', 'user_id', 'client_ref', 'direction', 'number', 'extension', 'outcome',
        'duration_seconds', 'disposition', 'disposition_snapshot', 'notes', 'transferred_to', 'started_at', 'hangup_party',
    ];

    protected function casts(): array
    {
        return ['duration_seconds' => 'integer', 'disposition_snapshot' => 'array', 'started_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    public function summary(): array
    {
        return [
            'id' => (int) $this->id, 'mode' => 'simulation', 'direction' => $this->direction, 'number' => $this->number,
            'extension' => $this->extension, 'outcome' => $this->outcome, 'duration_seconds' => $this->duration_seconds,
            'disposition' => $this->disposition_snapshot['code'] ?? $this->disposition,
            'disposition_label' => $this->disposition_snapshot['label'] ?? ($this->disposition === null ? null : ucfirst(str_replace('_', ' ', $this->disposition))),
            'notes' => $this->notes, 'transferred_to' => $this->transferred_to, 'hangup_party' => $this->hangup_party,
            'started_at' => $this->started_at->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
