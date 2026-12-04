<?php

declare(strict_types=1);

namespace App\Modules\Integrations;

use Illuminate\Database\Eloquent\Model;

final class Subscription extends Model
{
    protected $table = 'integration_subscriptions';
    protected $fillable = ['organization_id','name','signing_key'];
    protected $visible = ['id','organization_id','name','created_at'];
    protected function casts(): array {return ['signing_key'=>'encrypted'];}
}
