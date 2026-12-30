<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Carriers\TechPrefix;
use App\Modules\Workspace\ConfigurationRecord;

final class TechPrefixTest extends WorkspaceTestCase
{
    private function trunk(int $org, string $host, array $more = []): ConfigurationRecord
    {
        return ConfigurationRecord::forceCreate(['organization_id' => $org, 'kind' => 'sip-profiles', 'name' => 'Trunk '.$host, 'version' => 1,
            'fields' => ['host' => $host, 'port' => 5060, 'status' => 'ready', 'asset_code' => 'T'.str_replace('.', '', $host)] + $more]);
    }

    public function test_the_carrier_trunks_tech_prefix_is_used_and_the_long_standing_prefix_is_the_fallback(): void
    {
        [, $org] = $this->member('owner', 'admin');
        config(['dialer.carrier_trunk_host' => '198.51.100.20']);

        // No trunk record, an empty prefix, or an unusable one: the old prefix.
        self::assertSame('11256', TechPrefix::carrier());
        $record = $this->trunk($org->id, '198.51.100.20', ['tech_prefix' => '']);
        self::assertSame('11256', TechPrefix::carrier());

        // The trunk's own prefix, digits only; another trunk's prefix never applies.
        $this->trunk($org->id, '198.51.100.21', ['tech_prefix' => '999']);
        $record->fields = [...$record->fields, 'tech_prefix' => '77#42'];
        $record->save();
        self::assertSame('7742', TechPrefix::carrier());

        // A deleted trunk no longer supplies a prefix.
        $record->delete();
        self::assertSame('11256', TechPrefix::carrier());
    }
}
