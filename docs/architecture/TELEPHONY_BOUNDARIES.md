# Telephony boundaries

M01 uses a mock provider configuration and synthetic data. Application startup, readiness, CI and migrations must succeed or fail using only the application lab. None of these paths may connect to production VICIdial, Asterisk, their databases or a carrier. The current scope excludes live calls, deploys and changes to provider configuration.

## Ownership and allowed behavior

| Owner | Scope | Boundary |
|---|---|---|
| VICIdial | Native MariaDB, native campaign/agent state, scheduling and dialer modes | Preserve the installed deployment. Native capabilities and permissions remain unverified until M04. |
| Asterisk and media operators | Call control, channels, dialplan, signaling and recordings | Keep side-effecting control paths outside the application and every synthetic test. |
| Laravel business modules | Authorized application metadata, approvals, history and reports in PostgreSQL | Compare desired and observed values and report differences. Persisting a draft or comparison has no telephony effect. |
| M04 provider adapter | Provider-specific authentication, normalization, mappings, freshness and error translation | Start with the verified read-only contract and deterministic fixtures after prerequisites. Keep credential references server-side. |
| React client and Reverb | Authorized normalized views and read-only updates | Clients have no native credentials or transport access. Reconnect from a scoped snapshot. |

## Progression through the backlog

1. **M01 foundation.** Select mock mode and verify the application without provider credentials. Do not add production hostnames, driver fallbacks or native network dependencies. The M04 adapter remains a separate module.
2. **M04 read contract.** Inventory the specific deployed revision, license, native schema and available functions in an authorized lab. Record scope, evidence, failure modes and capability status. Unsupported or unverified operations remain unavailable. Contract-test malformed responses, timeouts and provider errors with fixtures.
3. **M05–M12 observations and drafts.** Correlate provider identifiers within tenant scope. Record observation time and source, handle duplicates and out-of-order data, distinguish unknown from offline, and flag stale or conflicting values. Keep lead reconciliation, desired campaign settings, IVR graphs, inventory and routing drafts local.
4. **M13 and M14 simulation.** Evaluate abstract dialing and routing behavior on synthetic inputs. A requested callback creates a scoped record. A preference, scheduled time, eligibility decision or approved draft never initiates a call.
5. **M15–M20 downstream use.** Authorize recordings before issuing short-lived access, preserve evidence for history and billing, and isolate reporting and export jobs from provider control. M20 owns restoration and release evidence.

## Conditions for future integration

An authorized lab read requires a verified M04 capability, least-privilege credentials, specific resource scope and tests of failure and stale-state behavior. An unavailable provider must not be presented as healthy. Any future proposal for writes or live control needs separate authorization, compliance and jurisdiction review, telephony specialist sign-off, isolated lab evidence and a rollback owner. The current tickets do not grant production activation.

Track the installed revision, licensing, actual topology and release authority as unresolved requirements. The canonical backlog records the original acceptance criteria for [M04](../../mdtasks/M04-provider-adapter.md), [M06](../../mdtasks/M06-compliance.md), [M13](../../mdtasks/M13-dialing-domain.md) and [M20](../../mdtasks/M20-system-administration-and-release.md).
