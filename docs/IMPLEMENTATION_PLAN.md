# Implementation and verification plan

The [canonical module index](../mdtasks/README.md) defines 20 modules and 63 tickets. Each ticket retains its original dependencies and acceptance criteria. The owner approved continuous local implementation on 3 December 2026. The [current verification report](PROJECT_STATUS.md) records the resulting software and test evidence.

## Contact center interface review

Use the [33-destination comparison](MORPHEUS_MODULES.md) to track remaining work. Custom module roles, group assignments, queue staffing, DID screening and list calling windows have persisted contracts. Campaign creation, duplication and settings share a full-page editor. The six dial modes expose different settings. The next campaign integration work is authorized live observations, native hopper operations and runtime verification. Per-report and per-campaign record restrictions remain open.

The [screen audit](PHASE02_AUDIT.md) and [feature parity matrix](VICIDIAL_FEATURE_PARITY.md) record the local product correction. Native integration, Redis, retention approval and formal review remain separate acceptance gates.

## M01 Foundation

| Ticket | Implementation and verification sequence | Acceptance still needed |
|---|---|---|
| M01-T01 | Resolve the PHP and JavaScript locks, check the native PHP environment, lint both codebases, run the tests, build the client and inspect source exclusions. | Hosted CI, linked PR and reviewer sign-off. |
| M01-T02 | Verify effective loopback targets privately, inspect the existing schema, apply reviewed forward migrations to the isolated test database first and development database second. Repeat migration checks. Exercise liveness, both dependency probes, failure logging and recovery. | Approved persistent Redis, queue and cache checks, healthy readiness and recovery on that service. |
| M01-T03 | Compose OpenAPI, match it to the registered Laravel routes, compare source/export/HTTP bytes and exercise the envelopes against real responses. Check React request IDs, degraded service and recovery. | Formal prerequisite closure, hosted evidence and reviewer approval. |

The [M01 runbook](M01_BACKEND_VERIFICATION.md) contains the original preflight and service verification commands. The [application guide](../README.md) covers the expanded workspace and migration set.

## Module sequence and next acceptance work

| Module | Verified local implementation or simulation | Remaining evidence or boundary |
|---|---|---|
| M02 Identity and access | Sanctum first-party sessions, CSRF, expiry, revocation, platform roles and queryable redacted audit. | Local authentication and permission tests passed. Hosted review is outstanding. |
| M03 Organizations and teams | Organizations, branches, teams, membership roles and versioned settings. | Membership, platform permission and resource scope are enforced together. |
| M04 Provider adapter | Capability matrix, deterministic read adapter, observation normalization and fixture errors. | Native revision, license and supported read interfaces require authorized inventory. |
| M05 Agent management | Organization registry, unique provider mappings and observed status transitions. | State input is simulated. Native agent sessions remain unverified. |
| M06 Compliance | Consent evidence, revocation, DNC, eligibility reasons and restricted retention review. | Jurisdiction approval and authorized erasure rules remain open. Missing policy denies contact. |
| M07 Lead and list management | Lists, custom fields, scoped lead changes, CSV preview/apply, quarantine and reconciliation. | Provider comparison uses an independent fixture. |
| M08 Campaign management | Scoped campaigns, versioned draft, validation, independent approval and publication history. | Publication changes local desired state. Provider comparisons are simulated. |
| M09 Call history | Correlation, legs, duplicate/late events, stable timelines and scoped history. | All call observations are synthetic. |
| M10 Inbound and IVR | Destination and queue registries, validated menu graphs and inbound history. | Preview checks loops, fallback and ownership. Source activity is simulated. |
| M11 SIP and carrier inventory | Carrier metadata, opaque references, versioned configuration and discrepancy review. | No SIP login, registration or native configuration activation. |
| M12 Routing policy | Scoped, versioned policy drafts, validation and deterministic route previews. | Simulates policy decisions against local approved destinations. |
| M13 Dialing domain | Capability inventory, guarded simulation and historical outcomes. | No dialer scheduler, provider connection or call-control capability. |
| M14 Callbacks and dispositions | Timezone-aware callback records, disposition history and transactional opt-out suppression. | Uses synthetic subject/call references. Eligibility still requires M06 policy. |
| M15 Recordings and QA | Metadata, private expiring grants, versioned QA reviews and controlled sample playback. | Only a generated calibration sample is available. The external media store is unverified. |
| M16 Live monitoring | Freshness-aware scoped snapshot and private Reverb/Echo invalidations with reconnect. | WebSocket transport verified on loopback. Event sources are synthetic. Fleet scaling remains open. |
| M17 Reporting and analytics | Daily metrics, timezone windows, reconciliation, authorized expiring aggregate exports and replay. | Local queue dispatch verified. Redis worker persistence and restart remain open. |
| M18 Billing and rates | Immutable rate versions, usage reconciliation and explicit currency/rounding. | Uses synthetic usage. External invoicing and settlement are outside the local workflows. |
| M19 Integrations | Scoped revocable API clients, local signed event receipts and CRM mapping previews. | Delivery is simulated in process. External account, credential and delivery acceptance remain open. |
| M20 System administration and release | Private health/settings, correlated alerts, security review, restore drill and release runbook. | Native restore passed. Release authority, external alerting and operational targets remain open. |

Use the [dependency register](architecture/MODULE_DEPENDENCIES.md) before changing a producer/consumer interface. Re-run the affected scoped authorization tests and the complete integrated suites after changes to common middleware or database policy. Rebuild the API document and frontend before authenticating the browser against the changed server.

## External acceptance sequence

1. Verify one approved native Redis service on loopback. Exercise persistence, a real queued export, outage recovery, healthy readiness and worker restart. Record the configured logical separation of cache and queue. [Environment and gate](KNOWN_ISSUES.md)
2. Have the database operator rehearse the restricted runtime/migration-role split on an isolated database. Record authorization, monitoring, backup retention and recovery objectives. [Role transition](KNOWN_ISSUES.md)
3. Have the responsible owners verify native interface licensing, jurisdiction/retention rules, private media ownership and external integration contracts. Keep the approved boundaries active until each prerequisite has evidence. [Telephony boundaries](architecture/TELEPHONY_BOUNDARIES.md)
4. Run hosted CI and obtain linked review evidence only when authorized. Review residual risks and sign off in ticket dependency order before an independent release decision.
