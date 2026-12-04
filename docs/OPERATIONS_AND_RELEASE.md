# Operations and release

## Local observability

Administrators can open **System administration** or use the authenticated `GET /api/v1/system/metrics`. The response reports the public application database’s query latency, failed-job count, both configured Redis connections, the loopback Reverb health check and the most recent Redis worker heartbeat. A worker heartbeat records its polling loop. A synchronous local queue reports `synchronous`. Active alerts also generate a structured `system.health_alert` log event tagged with the request ID. The event payload is limited to the component and reason. Authenticated application metrics require a working session store. Use the separate M01 liveness/readiness probes to diagnose startup or session-store failure.

`GET /api/v1/system/settings` exposes only the approved driver names, provider mode and alert thresholds. `PATCH /api/v1/system/settings` requires system management permission, CSRF protection and the expected revision. The change and actor audit entry commit together. PostgreSQL credentials, raw job records, endpoints, tokens and secrets are outside the response. Redis and Reverb alerts are local observations. External notification delivery, 24-hour monitoring ownership and on-call escalation still need acceptance in the release environment.

## Backup ownership and recovery rehearsal

The application database operator owns PostgreSQL backups, encrypted storage, custody of keys, restore permissions and retention. Telephony operators own native MariaDB, Asterisk and media backups. Record the named owners, retention period, approved recovery point and recovery time before production. Keep application backups and sensitive queued payloads in private storage. A production restore requires independent approval, an identified restore destination, limited restore credentials and a recovery log.

From PowerShell 7.4+ in the native Windows workspace, run the [restore rehearsal](../infrastructure/rehearse-restore.ps1). It authenticates separately to the restricted development **test** lab. It reads only its public schema and migration ledger, creates a fresh SCRAM-protected loopback cluster, restores the schema into a new fixture source, adds one synthetic organization and branch, creates a custom-format archive, then restores it into a separate empty database. It compares columns, types, defaults, constraints, migration history and the linked fixture. The temporary cluster stops on exit. The ignored rehearsal directory retains a checksum, sanitized result, schema metadata and synthetic archive. Dependency and application passwords are excluded from the archive and the result.

```powershell
Set-Location D:\Dialer
& .\infrastructure\rehearse-restore.ps1
```

The 3 December 2026 rehearsal restored **47 public tables and 19 migration receipts** into a separate database. The schema, constraints and receipt checks matched. The linked branch/organization survived and the destination contained zero user rows. Archive SHA-256 was `4eb0719f3816557864141b73bb6496ffa68fb9331351e55d98fffae3959bec24`. The run took 18.8 seconds including local cluster setup. A data-volume exercise, encrypted off-host copy, point-in-time recovery, media restore and measured production recovery objectives remain outstanding. The source and destination were local synthetic databases.

## Security and approval evidence

| Boundary | Locally verified control | Release evidence still needed |
|---|---|---|
| Subscriber and tenant access | Session expiry/revocation, CSRF, scoped role checks, negative cross-tenant cases and restricted response fields | Independent security review and approved operator access matrix |
| PostgreSQL | Separate test identity, checked forward migrations, scoped foreign keys, authoritative UTC session and synthetic restore | Least-privilege development/runtime role. The supplied development login has cluster-superuser privileges. Assign backup owners and recovery objectives. |
| Telephony and consent | Only local synthetic components execute. Dialing dry runs consult M06. Unsupported native capabilities and missing jurisdiction policy deny contact. | Installed revision/license evidence, legal policy approval, specialist review and isolated native read verification |
| Monitoring and dependencies | Scoped local private metrics, redacted logs, tested failure signals and fallback labels. Composer and both npm lock audits returned zero known advisories during this review. | Persistent real Redis and worker operation under load, monitored Reverb recovery, external alert delivery, hosted CI and linked review evidence |
| Release decision | Local audit trails, synthetic tests and health evidence recorded per ticket | An open critical finding, missing required review, failed restore, tenant-isolation failure or missing activation authorization blocks release |

## Deployment and rollback procedure

1. The release owner identifies the immutable artifact, reviewed change set, dependency locks, required migrations and exact source/target versions. Obtain CI, security, database, privacy and telephony approvals and record the decision. Keep production provider integration disabled pending its separate specialist phase.
2. In a representative isolated Ubuntu lab, deploy the locked React bundle and Laravel artifact with the reviewed Nginx/PHP-FPM configuration. Keep `.env` outside the web root, disable debug output, apply TLS, and restrict probes, Reverb publishing, database and queue traffic to their approved audiences. Run workers and Reverb under separate service identities. Select explicit database, cache, queue, broadcasting and backup destinations.
3. Verify the effective target database identity and current migration ledger read-only. Review each forward migration, projected locks, affected objects and compatibility with the running application. Take and verify a recoverable backup before applying the reviewed migrations. Roll out an application version compatible with the migration sequence. Compare the resulting ledger and constraints, then verify that a second forward migration finds nothing pending.
4. Verify login, CSRF, tenant and token boundaries, mock-only dispatch restrictions, known failure/recovery behavior, the actual OpenAPI contract, workers and private operational metrics. Exercise queue recovery and a restore in a distinct destination. Keep the new release out of traffic if an acceptance check fails.
5. For application rollback, route traffic back to the previous compatible immutable release, stop the affected worker consumers at a safe boundary, retain logs and preserve the database. A corrective forward migration requires its own review. A recovery involving lost rows uses an independently authorized restore into a **new** destination, followed by validation and planned cutover. Never run a reset, wipe, or blanket down migration against an existing database.
6. Record the sign-offs, timestamps, migration receipts, synthetic tests, residual issues and rollback owner in the release record. Any live telephony or customer communication needs a separate activation plan and explicit specialist authorization.
