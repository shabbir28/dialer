# Database architecture

Laravel uses PostgreSQL for application-owned tables through Eloquent and versioned migrations. Development targets the existing local database selected in the private `backend/.env`. It can contain tables and data owned by other applications. Tests target the separate, isolated PostgreSQL database through `backend/.env.testing`. PHPUnit fixes its loopback port at 55432. A standalone testing profile may select another loopback port for its isolated database. Keep the native VICIdial MariaDB database under provider ownership.

## Who owns a record?

Each row in `campaign_version_options` belongs to one campaign revision. A new draft records a snapshot of the selected settings. Earlier revisions without an options row read as an empty object. The service verifies linked resources within the campaign organization before accepting local IDs.

The `local_audio_clips` table holds normalized training audio keyed to an Audio Library record. The `soundboard_clip_slots` table orders clips within one board. Media writes lock the parent and compare its version in the same transaction. Reads enforce organization membership, domain permissions and active records. The call recording and retention tables have separate access rules.

The organization-owned `configuration_records` table holds typed local configuration and rehearsal records. It has an organization foreign key, a kind discriminator, version, JSONB fields, timestamps and a soft archive. An index covers organization, kind and archive state. The [module comparison](../MORPHEUS_MODULES.md) describes where these definitions are consumed.

| Record or state | Authoritative owner | Permitted application use |
|---|---|---|
| Laravel migration history and application infrastructure tables | M01, PostgreSQL | Track application changes by migration and verify them against the isolated test database. |
| Identities, roles, token grants, audit, organizations, teams and settings | M02/M03, PostgreSQL | Scope reads and writes to authorized memberships. Version settings and redact audit fields. |
| Consent evidence references, suppression, authorized lead metadata, desired campaign and routing policies | M06–M08/M12, PostgreSQL | Preserve provenance and approval history. Changes to desired state are local transactions. |
| Native VICIdial lists, campaigns, users, call logs and scheduler state | VICIdial, native MariaDB | A later verified read adapter may normalize specifically authorized observations. Keep native migrations and database access outside application modules. |
| Asterisk channels and media, provider recordings and carrier activity | Telephony provider or media owner | Store scoped references and permitted historical projections. Recording objects remain access controlled. |
| Imported events, call history projections, QA, metrics and reconciliation results | Owning application module, PostgreSQL | Keep source identity, observed time and processing time so stale or disputed data can be traced. |
| Cache entries, queued work and real-time delivery | Redis and Laravel runtime | Use environment-specific configuration. Rebuild cached views from their owner. Persist decisions requiring audit in PostgreSQL. |

## Schema boundaries

M01 uses Laravel's migration ledger and a `failed_jobs` table for failed Laravel Queue jobs. Check the ledger structure, migration entry, related catalog objects and failed-job schema before applying the reviewed forward migration. Existing unrelated relations and rows retain their owners and contents. Limit access to failed job payloads and exceptions, and keep secrets and customer data out of queued commands. The 19 forward migrations now cover 47 application and infrastructure tables on the verification databases. M04 supplies a read-only provider contract and M16 consumes committed observations without an additional table. Never run application migrations against MariaDB. Keep credentials and development connection identifiers in the private profile. Runtime permissions should match the application's CRUD needs.

Business tables that belong to an organization carry its key. When a child and parent must share scope, enforce their relationship with a scoped key or equivalent database constraint. Pair uniqueness rules with the actual scope, such as organization plus external identifier. Provider references use a namespace and a provider ID separate from the application primary key. Cross-system foreign keys and distributed transactions are unsupported.

Reconciliation uses stable event identities, uniqueness and transactions to survive redelivery. Compare freshness before advancing a projection, retain gaps or unknown states explicitly, and record discrepancies for review. A stale provider snapshot cannot overwrite a newer one. Local opt-out and suppression updates commit atomically in the M14 disposition transaction.

Store instants with a timezone-aware type and exchange UTC timestamps. Preserve local timezone context for requested callbacks and reporting periods. M18 keeps currency, integer minor-unit or micro-unit amounts and the immutable rate version together. Set indexes using actual scoped queries and their stable pagination order.

## Migrations and verification

1. Run the read-only preflight for the intended private profile. Verify the actual PostgreSQL identity against the effective configuration and review only sanitized catalog counts and migration status. The verifier permits unrelated tables and rejects conflicting M01 objects. [Verification runbook](../M01_BACKEND_VERIFICATION.md)
2. Review the proposed Laravel migration and its effects on existing rows. For a required column on populated data, plan additive schema, backfill and constraint validation in a compatible order.
3. Exercise the forward migration on the isolated test database. For the existing development database, apply only the specific reviewed additive migration that the preflight identifies as pending. Run the postflight and repeatability check. Inspect the expected columns, constraints and ledger entry.
4. Exercise affected API and retry paths. Preserve existing tables and records. Recovery on the existing development database requires a reviewed forward correction or separately authorized restore process.

Retain existing data. Database reset, bulk wipe, destructive test setup against a shared database and automatic provider synchronization are outside the development workflow. The M20 PostgreSQL rehearsal restored a schema-only copy plus linked synthetic organization/branch records into a fresh isolated destination. Column, constraint and migration-ledger fingerprints matched. Release still requires approved backup retention and recovery objectives.
