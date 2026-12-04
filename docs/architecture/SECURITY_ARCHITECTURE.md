# Security architecture

Treat the browser, API clients, queue payloads and provider observations as separate trust boundaries. The API accepts the minimum data needed for each operation. Route registration is explicit. M01 exposes foundation probes and the API contract in the lab. Privileged resources wait for the M02 identity and policy layer.

| Boundary | Required control | Evidence at the owning ticket |
|---|---|---|
| Browser to Laravel | Sanctum first-party session authentication, CSRF protection on state changes, explicit trusted frontend origins, secure cookies over TLS in deployment | Reject expired and revoked sessions. Exercise CSRF and expected authenticated paths. |
| Client to business resource | Resolve organization membership for the authenticated actor, apply an authorization policy, and scope queries including list, count and export queries | Deny cross-role and cross-organization access, including guessed identifiers and nested relationships. |
| External API clients | M19 issues revocable scoped credentials with expiry, displays a secret once and protects it at rest | Reject a revoked or expired credential and a valid credential lacking permission. |
| Queue workers, subscriptions and exports | Carry stable identifiers with tenant context, recheck permission at execution or delivery, authorize private Reverb channels on subscribe | Deny a cross-tenant subscription, revoke access to a pending export, test expired file grants. |
| Provider data | Limit access to the reviewed adapter. Validate input, sanitize errors, keep secrets server-side | Fixture tests cover malformed, delayed, stale and disconnected responses. |
| Foundation probes and logs | Keep responses small. Exclude exception messages with connection parameters, credentials, stack traces, request bodies and PII from client responses and operational telemetry | Check negative-path payloads, correlation IDs and structured log fields with synthetic data. |

## Authentication and scope

Sanctum authenticates the caller. Roles map to named actions and Laravel Policies evaluate those actions against the target resource and its organization. An access token's abilities further constrain the caller. Obtain organization scope from authenticated membership and the route's resource relationship. Validate each nested resource under the already-authorized parent. Apply the same check on list queries, individual resources, background work and private channels.

Use an allowlist of input fields and narrowly scoped output resources. A user-supplied organization or role is a request for access and must be checked. Carry the request ID, operation, actor identifier and approved scope into the M02 audit trail for privileged actions. Log a redacted result and avoid copying raw request data. Access to audit history requires its own permission.

## Secrets and sensitive data

- Keep credentials and application keys in environment-specific secret storage. Commit a safe environment example. Limit production debug output and access to logs, metrics and readiness endpoints through deployment controls.
- Keep SIP credentials, credential references, contact numbers and recording locations out of inventory and diagnostic responses. Store approved recording metadata and issue short-lived playback grants only after checking consent and access when M15 is implemented.
- Scope imports and exports by tenant, validate incoming fields and provenance, and give generated exports a bounded lifetime. An opt-out updates suppression within the same transaction as its disposition.
- Fail eligibility closed when consent evidence or policy is missing, a contact has revoked consent, or suppression applies. M06 owns the jurisdiction-specific decision and privacy lifecycle. Retention durations require review.

## Release gate

M01 binds development to isolated application services and a mock provider. Keep all production telephony paths unavailable during this phase. The release team must review dependency findings, unresolved critical issues, backup restoration, tenant isolation, compliance and specialist sign-off before deployment. Track assigned reviewers and evidence against M20. Authority to implement a ticket does not confer authority to push, deploy or activate telephony.
