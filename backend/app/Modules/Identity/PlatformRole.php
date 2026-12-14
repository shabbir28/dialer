<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

final class PlatformRole extends Model
{
    public const CODE_PATTERN = 'regex:/\A(?:admin|super_admin|agent|team_lead|custom:[1-9][0-9]{0,17})\z/D';

    protected $table = 'identity_platform_roles';

    protected $fillable = ['name', 'name_key'];

    protected function casts(): array
    {
        return ['permissions' => 'array'];
    }

    /** Extra permissions on top of the Softphone, always limited to what the catalog allows. */
    public function extraPermissions(): array
    {
        return array_values(array_intersect(PermissionCatalog::keys(), (array) ($this->permissions ?? [])));
    }

    public function code(): string
    {
        return 'custom:'.$this->getKey();
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(User::class, 'platform_role_id');
    }

    public static function assignment(string $role): array
    {
        if (isset(User::ROLES[$role])) {
            return ['platform_role' => User::ROLES[$role], 'platform_role_id' => null];
        }
        $custom = self::query()->sharedLock()->find((int) substr($role, strlen('custom:')));
        if (! $custom) {
            throw ValidationException::withMessages(['role' => ['Select an available platform role.']]);
        }

        return ['platform_role' => 'custom', 'platform_role_id' => $custom->getKey()];
    }
}
