<?php

declare(strict_types=1);

namespace App\Modules\Calls;

use Illuminate\Database\Eloquent\Model;

final class CallRecord extends Model
{
    public $timestamps = false;
    protected $fillable = ["organization_id", "correlation_id", "last_event_at"];
    protected function casts(): array
    {
        return [
            "has_gaps" => "boolean",
            "started_at" => "immutable_datetime",
            "ended_at" => "immutable_datetime",
            "last_event_at" => "immutable_datetime",
        ];
    }

    public function summary(): array
    {
        return [
            "id" => $this->id,
            "organization_id" => $this->organization_id,
            "correlation_id" => $this->correlation_id,
            "state" => $this->state,
            "started_at" => $this->started_at?->utc()->toISOString(),
            "ended_at" => $this->ended_at?->utc()->toISOString(),
            "last_event_at" => $this->last_event_at->utc()->toISOString(),
            "leg_count" => $this->leg_count,
            "has_gaps" => $this->has_gaps,
            "source" => "synthetic",
        ];
    }
}
