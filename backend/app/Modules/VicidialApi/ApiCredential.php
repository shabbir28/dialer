<?php

declare(strict_types=1);

namespace App\Modules\VicidialApi;

use Illuminate\Database\Eloquent\Model;

/** One API user. The permission names follow the VICIdial user options so existing integrations map one to one. */
final class ApiCredential extends Model
{
    public const PERMISSIONS = ['api_access', 'view_reports', 'modify_leads', 'modify_users', 'modify_lists', 'modify_campaigns', 'delete_from_dnc', 'agent_api_access'];

    protected $table = 'api_credentials';
    protected $fillable = ['organization_id', 'username', 'password_hash', 'description', 'user_level', 'permissions', 'allowed_ips', 'active', 'created_by'];
    protected $hidden = ['password_hash'];

    protected function casts(): array
    {
        return ['permissions' => 'array', 'allowed_ips' => 'array', 'active' => 'boolean', 'last_used_at' => 'datetime'];
    }

    public function allows(string $permission): bool
    {
        return in_array($permission, (array) $this->permissions, true);
    }

    public function ipAllowed(string $ip): bool
    {
        $list = (array) $this->allowed_ips;

        return $list === [] || in_array($ip, $list, true);
    }
}
