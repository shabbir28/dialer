<?php

declare(strict_types=1);

namespace App\Modules\Organizations;

use App\Modules\Identity\User;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[UsePolicy(OrganizationPolicy::class)]
final class Organization extends Model
{
    use \Illuminate\Database\Eloquent\SoftDeletes;

    public $timestamps = false;

    protected $fillable = ["name"];

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, "organization_memberships")->withPivot(["role", "team_id"]);
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function teams(): HasMany
    {
        return $this->hasMany(Team::class);
    }

    public static function visibleTo(User $actor): \Illuminate\Database\Query\Builder
    {
        return \Illuminate\Support\Facades\DB::table("organizations as o")
            ->join("organization_memberships as m", "m.organization_id", "=", "o.id")
            ->where("m.user_id", $actor->getKey())
            ->whereNull("o.deleted_at")
            ->select("o.id", "o.name", "m.role");
    }
}
