<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/** Caller verifies the fixed test profile, run-specific organization name and owner first. */
function cleanupSyntheticDomains(int $organizationId): void
{
    if (!app()->environment('testing') || DB::connection()->getDatabaseName() !== 'dialer_test') {
        throw new RuntimeException('Expected isolated test database.');
    }
    $subscriptions=DB::table('integration_subscriptions')->where('organization_id',$organizationId)->pluck('id');
    DB::table('integration_receipts')->whereIn('subscription_id',$subscriptions)->delete();
    DB::table('integration_deliveries')->whereIn('subscription_id',$subscriptions)->delete();
    $lists=DB::table('lead_lists')->where('organization_id',$organizationId)->pluck('id');
    DB::table('lead_import_reviews')->whereIn('list_id',$lists)->delete();
    foreach (['softphone_calls','configuration_records','contact_suppressions','consent_records','inbound_flows','inbound_destinations','lead_records','lead_lists','integration_subscriptions','integration_mappings','personal_access_tokens','billing_reconciliations','billing_rates'] as $table) {
        DB::table($table)->where('organization_id',$organizationId)->delete();
    }
    foreach (['carrier_assets'=>'carrier_configuration_versions','campaigns'=>'campaign_configuration_versions'] as $table=>$versions) {
        $ids=DB::table($table)->where('organization_id',$organizationId)->pluck('id');
        if ($table === 'campaigns') {
            DB::table('campaign_version_options')->whereIn('version_id',DB::table($versions)->select('id')->whereIn('registry_id',$ids))->delete();
        }
        DB::table($versions)->whereIn('registry_id',$ids)->delete();
        DB::table($table)->whereIn('id',$ids)->delete();
    }
}
