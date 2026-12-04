<?php

declare(strict_types=1);

namespace App\Modules\ConfigurationReview;

use App\Modules\Campaigns\Campaign;
use App\Modules\Carriers\CarrierAsset;
use Illuminate\Http\Request;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

enum RegistryType: string
{
    case Campaign = 'campaigns';
    case Carrier = 'carriers';

    public static function for(Request $request): self
    {
        return self::from(strstr($request->route()->getName(), '.', true));
    }

    public function model(): string
    {
        return $this === self::Campaign ? Campaign::class : CarrierAsset::class;
    }

    public function versionsTable(): string
    {
        return $this === self::Campaign ? 'campaign_configuration_versions' : 'carrier_configuration_versions';
    }

    public function revisions(): Builder
    {
        $table = $this->versionsTable();
        $query = DB::table($table)->select($table.'.*');
        if ($this === self::Campaign) {
            $query->leftJoin('campaign_version_options as o', 'o.version_id', '=', $table.'.id')->addSelect('o.options');
        }
        return $query;
    }

    public function kinds(): array
    {
        return $this === self::Campaign ? ['service', 'outreach'] : ['server', 'endpoint', 'carrier'];
    }

    public function states(): array
    {
        return $this === self::Campaign ? ['active', 'paused'] : ['online', 'maintenance', 'offline'];
    }
}
