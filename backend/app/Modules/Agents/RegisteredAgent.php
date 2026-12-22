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
    protected $fillable = ["organization_id", "name", "provider_id", "user_id"];
    protected function casts(): array
    {
        return ["observed_at" => "immutable_datetime"];
    }

    /** Lists an agent account under Manage Agents (once; safe to repeat). */
    public static function forAccount(int $organization, int $user, string $name): self
    {
        return self::withTrashed()->firstOrCreate(
            ["organization_id" => $organization, "provider_id" => "mock:" . $organization . ":user-" . $user],
            ["name" => mb_substr($name, 0, 100), "user_id" => $user],
        );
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
            "user_id" => $this->user_id,
            "source" => "synthetic",
        ];
    }
}
