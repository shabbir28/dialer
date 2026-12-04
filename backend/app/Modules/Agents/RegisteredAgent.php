<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

final class RegisteredAgent extends Model
{
    use SoftDeletes;

    protected $table = "agent_registrations";
    protected $dateFormat = "Y-m-d H:i:s.uP";
    public $timestamps = false;
    protected $fillable = ["organization_id", "name", "provider_id"];
    protected function casts(): array
    {
        return ["observed_at" => "immutable_datetime"];
    }

    public function summary(): array
    {
        return [
            "id" => $this->id,
            "organization_id" => $this->organization_id,
            "name" => $this->name,
            "provider_id" => $this->provider_id,
            "state" => $this->state,
            "observed_at" => $this->observed_at?->utc()->toISOString(),
            "source" => "synthetic",
        ];
    }
}
