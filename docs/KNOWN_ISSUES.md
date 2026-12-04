# Known issues and release gates

The [administration comparison](MORPHEUS_MODULES.md) lists gaps for each destination. Custom roles restrict module-level read and manage permissions. Per-report and per-campaign record restrictions, legacy group keys, bulk platform-user creation and several key scopes remain open. Queue staffing and DID screening are locally configurable. SIP registration, media and live carrier behavior depend on an approved provider environment.

| Affected work | Evidence and impact | Exit condition |
|---|---|---|
| M11/M12 SIP interoperability and capacity | Channel counts, OpenSIPS dialog load and peer capabilities are synthetic inputs. The preview has no live admission or hardware measurement. | Verify Asterisk modules, provider signaling/media, destination mapping, failover behavior and sustainable per-node channel limits on approved isolated equipment. [Sizing assumptions](architecture/TELEPHONY_ROUTING.md) |
| M01-T02, Redis-backed queue/cache and worker tests | Host checks found no Redis-compatible server or listener. The real readiness probe returns 503. File cache and synchronous dispatch support local module work. | Verify both logical connections, worker behavior, persistence and outage recovery on an approved isolated native service. |
| Hosted CI and PR checklist items across the backlog | The owner deferred GitHub operations. Test results are local. | Link hosted builds and reviewed changes in the release phase. |
| M04-T01/T02 and downstream native observations | No authorized native revision, license inventory or specified lab credentials. | A specialist verifies ownership and read capabilities in an approved lab. Keep telephony synthetic. |
| M06-T03/T04 and dependent live eligibility | No jurisdiction policy or approved retention duration/deletion authority. | Legal and privacy owners approve a versioned policy and its evidence. Default eligibility is denied. |
| M15, M16 and M20 production operations | The local WAV fixture, private Reverb channel and native PostgreSQL restore passed. Authorized media storage, deployed Reverb topology, external alert escalation and recovery targets remain unspecified. | Record ownership, access, recovery and specialist evidence before activation. |
| Application database privileges | The owner-supplied development login is a cluster superuser. Test credentials are restricted. | Rehearse and approve the role transition below. |

## Local behavior while external gates remain open

- File cache and synchronous Laravel jobs support local development. Readiness continues to check real Redis. Permission revocation, private channels and report downloads were tested in the local environment.
- A signed M19 delivery creates a bounded in-process synthetic receipt. CRM mappings perform local validation and preview. Carrier references, simulations and recording samples use synthetic resources.
- The isolated M20 restore copied schema and a deliberately linked organization/branch fixture. Release needs approved backup retention, encryption ownership, restore targets, delivery windows and a separate operational decision. [Rehearsal and release runbook](OPERATIONS_AND_RELEASE.md)
- The audited PHP and two npm lockfiles returned zero known advisories at review time. Recheck the locks and outstanding threat-model decisions before any release. [Security verification](SECURITY_VERIFICATION.md)

## Restricted application-role transition

1. Inventory the application-owned relations, sequences, migration ledger and session/queue usage. Identify unrelated objects and their owners before choosing privileges. Keep the current login and grants operational throughout the rehearsal.
2. With the database operator, create a separate schema owner/migration identity and a login for runtime traffic. The runtime role needs database CONNECT, schema USAGE, the minimum SELECT/INSERT/UPDATE/DELETE privileges per application table and USAGE on its generated-ID sequences. Give audit storage append access and narrowly scoped audit reads. Keep schema CREATE, ownership, role administration, database creation and superuser privileges away from the runtime login.
3. Configure default privileges for future objects created by the migration owner. Have the operator review any ownership transfers or grants individually. Record secret references in the approved private store, and use a dedicated migration session for forward DDL.
4. On an isolated database, verify login, sessions, audit writes, organization isolation, background jobs and normal CRUD using the restricted role. Confirm administrative DDL and unrelated table access are denied. Verify migration repeatability separately with the migration identity.
5. After owner approval, switch the runtime credentials only in its private environment and restart that application instance. Recheck liveness, readiness and scoped API tests. Retain the prior credential privately during the rollback window. Retirement of the previous access requires a separate operator decision.

No role or grant was changed for this plan.
