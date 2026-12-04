-- Rename the Laravel migration ledger entries to match the renamed migration files.
-- Run ONCE on each existing database that already applied these migrations (development, test, ...).
-- It only edits the `migrations` bookkeeping table. It does not touch application tables or data.
-- Safe to re-run: rows already renamed (or databases that never ran the old names) are skipped.
--
--   psql -h 127.0.0.1 -p <port> -U <user> -d <database> -v ON_ERROR_STOP=1 -f infrastructure/rename-migration-ledger.sql
--
-- To undo, swap the two columns of the mapping below (or restore from backup).

BEGIN;

WITH renames(old_name, new_name) AS (VALUES
    ('2026_12_03_000001_create_identity_tables', '2026_12_03_000001_create_users_sessions_and_identity_audit_tables'),
    ('2026_12_03_000300_create_organization_directory', '2026_12_03_000300_create_organizations_teams_memberships_and_settings_tables'),
    ('2026_12_03_000500_create_agent_registry', '2026_12_03_000500_create_agent_registrations_and_observation_events_tables'),
    ('2026_12_03_000600_create_compliance_registers', '2026_12_03_000600_create_consent_records_and_contact_suppressions_tables'),
    ('2026_12_03_000700_create_lead_lists', '2026_12_03_000700_create_lead_lists_records_and_import_reviews_tables'),
    ('2026_12_03_000800_create_campaign_registry', '2026_12_03_000800_create_campaigns_and_configuration_versions_tables'),
    ('2026_12_03_000900_create_call_history', '2026_12_03_000900_create_call_records_legs_and_events_tables'),
    ('2026_12_03_000901_add_call_observation_direction', '2026_12_03_000901_add_direction_and_queue_code_to_call_records_table'),
    ('2026_12_03_001000_create_inbound_registries', '2026_12_03_001000_create_inbound_destinations_and_flows_tables'),
    ('2026_12_03_001100_create_carrier_inventory', '2026_12_03_001100_create_carrier_assets_and_configuration_versions_tables'),
    ('2026_12_03_001200_create_routing_policy_drafts', '2026_12_03_001200_create_routing_policies_versions_and_simulations_tables'),
    ('2026_12_03_001300_create_dialing_simulations', '2026_12_03_001300_create_dialing_simulations_table'),
    ('2026_12_03_001400_create_callback_registers', '2026_12_03_001400_create_callbacks_and_call_dispositions_tables'),
    ('2026_12_03_001500_create_recording_review', '2026_12_03_001500_create_recording_metadata_and_qa_review_tables'),
    ('2026_12_03_001700_create_report_exports', '2026_12_03_001700_create_report_exports_table'),
    ('2026_12_03_001800_create_billing_tables', '2026_12_03_001800_create_billing_rates_and_reconciliations_tables'),
    ('2026_12_03_001900_create_integration_tables', '2026_12_03_001900_create_api_tokens_and_integration_tables'),
    ('2026_12_03_002000_create_operational_settings', '2026_12_03_002000_create_system_health_settings_and_worker_heartbeats_tables'),
    ('2026_12_03_002100_create_configuration_records', '2026_12_03_002100_create_configuration_records_table'),
    ('2026_12_03_002101_create_campaign_version_options', '2026_12_03_002101_create_campaign_version_options_table'),
    ('2026_12_03_002102_create_local_media_tables', '2026_12_03_002102_create_local_audio_clips_and_soundboard_slots_tables'),
    ('2026_12_03_002103_add_client_key_prefix', '2026_12_03_002103_add_client_key_prefix_to_personal_access_tokens_table')
)
UPDATE migrations m
   SET migration = r.new_name
  FROM renames r
 WHERE m.migration = r.old_name
   AND NOT EXISTS (SELECT 1 FROM migrations x WHERE x.migration = r.new_name);

-- Verification: this must return zero rows (no old-style names left).
SELECT migration
  FROM migrations
 WHERE migration IN (
    '2026_12_03_000001_create_identity_tables',
    '2026_12_03_000300_create_organization_directory',
    '2026_12_03_000500_create_agent_registry',
    '2026_12_03_000600_create_compliance_registers',
    '2026_12_03_000700_create_lead_lists',
    '2026_12_03_000800_create_campaign_registry',
    '2026_12_03_000900_create_call_history',
    '2026_12_03_000901_add_call_observation_direction',
    '2026_12_03_001000_create_inbound_registries',
    '2026_12_03_001100_create_carrier_inventory',
    '2026_12_03_001200_create_routing_policy_drafts',
    '2026_12_03_001300_create_dialing_simulations',
    '2026_12_03_001400_create_callback_registers',
    '2026_12_03_001500_create_recording_review',
    '2026_12_03_001700_create_report_exports',
    '2026_12_03_001800_create_billing_tables',
    '2026_12_03_001900_create_integration_tables',
    '2026_12_03_002000_create_operational_settings',
    '2026_12_03_002100_create_configuration_records',
    '2026_12_03_002101_create_campaign_version_options',
    '2026_12_03_002102_create_local_media_tables',
    '2026_12_03_002103_add_client_key_prefix'
 );

COMMIT;
