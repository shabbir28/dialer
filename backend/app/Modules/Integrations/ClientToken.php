<?php

declare(strict_types=1);

namespace App\Modules\Integrations;

use Laravel\Sanctum\PersonalAccessToken;
use Illuminate\Support\Facades\File;

final class ClientToken extends PersonalAccessToken
{
    protected $table = 'personal_access_tokens';
    protected $fillable = ['organization_id','name','token','abilities','expires_at','prefix'];
    protected $visible = ['id','name','organization_id','abilities','expires_at','last_used_at','created_at','prefix'];

    public static function operationScopes(): array
    {
        return collect(File::json(resource_path('key-permissions.json')))
            ->pluck('operations')->flatten(1)->pluck('scope')->filter()->values()->all();
    }

    public function can($ability): bool
    {
        if (parent::can($ability)) {
            return true;
        }
        // Existing domain policies also check the underlying module and organization ability.
        // Resolve those only inside the single operation admitted by the key middleware.
        $operation = request()->attributes->get('client.operation');
        return $operation !== null && $operation['key'] === $this->getKey()
            && parent::can($operation['scope']) && in_array($ability, $operation['abilities'], true);
    }
}
