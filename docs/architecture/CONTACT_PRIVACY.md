# Contact privacy lifecycle

M06 stores a pseudonymous synthetic subject reference, consent scope, a source label, evidence reference, grant/expiry times, optional revocation and a required review date. The evidence object remains with its owner. PostgreSQL owns scoped suppressions and the local audit record. M14 can atomically create a suppression when an opt-out disposition is recorded.

| Event | Implemented local behavior | Release policy decision |
|---|---|---|
| Collection | Validate reference syntax, scope, provenance and future review/expiry. Reject raw telephone identifiers in subject fields. | Jurisdiction owner approves purposes and acceptable sources of evidence. |
| Use | Evaluate current suppression first. Missing, revoked or expired consent denies eligibility. Missing jurisdiction policy denies eligibility even on otherwise valid consent. | Approve and version the policy per jurisdiction with review and rollback ownership. |
| Access | Verified organization members can read data within their allowed domain. Mutations and due-review access require the appropriate platform and membership privileges. The review projection is scoped and paginated. | Privacy owner defines staff access, request verification, disclosure scope and audit retention. |
| Due review | Use the stored review date to list due evidence for an authorized reviewer. Expiry governs eligibility independently. | Establish retention periods, legal holds and separate preservation rules for evidence, audit and suppression. |
| Deletion or anonymization | The local review endpoint leaves records in place. Suppression survives consent revocation and lead archive. | Approve a scoped erasure workflow, independent authorization, hold checks, revocation propagation, backup handling and an auditable outcome before deletion. |

The [PostgreSQL regressions](../../backend/tests/Integration/ComplianceTest.php) exercise expiry, review access, rejection across organizations, revocation and suppression precedence. These are local software controls. The policy decisions above remain with the legal and privacy owners.
