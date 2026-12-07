# Identity and access implementation plan

| Ticket | Local implementation | Acceptance exercise |
|---|---|---|
| M02-T01 | Sanctum authenticates the first-party SPA through the web guard. Use Laravel's PostgreSQL session driver, regenerate the session and CSRF token on login, and invalidate both on logout. Bound idle and absolute lifetimes. | Exercise a real cookie-based login, missing CSRF on mutations, logout, expiration, administrative revocation and replay after invalidation. |
| M02-T02 | User policies distinguish role assignment, account administration, session revocation and audit reads. Organization roles come from the membership attached to each resource. A platform role alone cannot grant tenant access. | Check privileged and ordinary roles, anonymous callers, attempted self-demotion or self-deactivation, validation errors, and target account isolation. |
| M02-T03 | Each privileged mutation writes an allowlisted action, actor, scope, target identifier, timestamp and request UUID in the same database transaction as the mutation. The platform audit list uses deterministic pagination. | Verify the recorded actor, target and request ID, field redaction, permitted audit readers and unauthorized access. |

The loopback SPA gets its CSRF cookie from `GET /api/v1/auth/csrf`. It uses same-origin cookies and the decoded XSRF cookie in the `X-XSRF-TOKEN` header on mutations. Login accepts an email and password. The session response exposes the current account and its platform permissions. Development account provisioning uses a masked password prompt. Only its password hash is persisted.

Super Admin can manage platform identities and provision organizations. Admin receives organization-specific access through M03 membership. These are the two assignable platform roles. Existing administrators become Super Admin in the API, and existing operators become Admin. Existing audit accounts appear as Admin with restricted access and retain their audit permissions until a Super Admin explicitly selects a new role. The existing PostgreSQL role values preserve those permissions without a schema or data migration. Administrative changes that revoke access advance the target's session version in the same transaction. Deactivated accounts retain their audit identity. Scoped external credential issuance belongs to M19.

The [module tickets](../../mdtasks/M02-identity-and-access.md) and [status register](../PROJECT_STATUS.md) track what has actually been verified.
