# Development standards

Use [AGENTS.md](../../AGENTS.md) and the active ticket as the starting point. Work in module and ticket dependency order. The present implementation boundary ends at M01. A review of that foundation precedes any implementation in M02–M20.

## From ticket to change

1. Read the module's goal, prerequisites, ticket scope, acceptance criteria and definition of done. Identify who owns affected data, any external dependency, and the checks that demonstrate acceptance.
2. Keep PHP in `backend/`, frontend TypeScript in `frontend/`, native environment support in `infrastructure/` and cross-project verification in `tests/`. Keep package manifests, lockfiles and build scripts owned by the component that uses them. Review generated files before including them.
3. Keep controllers short. Validate inputs at the HTTP boundary, construct explicit inputs and inject application services. Place Eloquent models, queries and policies with the owning module. Use an interface where an external dependency or test double crosses a module boundary.
4. Commit schema changes with their Laravel migrations and review consequences for existing data. Emit versioned HTTP and event contracts, test changes that consumers depend on, and update the applicable architecture document.
5. Use small ticket-scoped changes. Reference the module and ticket in a proposed change and link the review and test evidence. Pushing and deploying require approval.

## Code and operational conventions

Prefer type-declared PHP arguments and return types, PSR-4 autoloading and Laravel conventions. Use consistent formatting and lint the resulting changes. Keep environment reads in configuration, then inject or read resolved configuration in application code so cached config and tests behave consistently. Validate required settings before work that could touch external state. Never print environment values that may contain credentials.

Use transactions for state changes that must succeed together. Give retried jobs and imports a stable identity, enforce it in storage and cover concurrent or repeated delivery with a test. Delay dependent work until its transaction commits. Use bounded timeouts for external reads. A timeout is an unknown observation and must remain distinguishable from a verified offline resource.

Keep log fields structured and allowlisted. Include the request ID, operation and outcome. Exclude secrets, raw provider responses and customer data. Diagnostic application logs and M02's privileged-action audit trail have different access and retention requirements.

## Verification evidence

| Change | Evidence to capture |
|---|---|
| Repository or packaging | Clean dependency resolution from the lockfile when available, syntax/style checks, CI build and isolated startup. |
| Application API | Feature tests through the HTTP kernel, actual requests against the loopback server, response bodies and headers, validation and failure cases, exported OpenAPI validation. |
| Schema | Migration status before and after running on the isolated PostgreSQL test database. Verify constraints and a repeat migration run against the same schema. |
| Dependencies | Healthy isolated services, a synthetic unavailable-dependency case returning the declared error and proof that liveness still succeeds. No production provider is needed. |
| Business authorization when in scope | Positive and denied cases for the relevant role, tenant or consent policy. Confirm representative records and operational logs exclude sensitive values. |

Record commands, results, environment identity and any checks that could not run in the ticket or linked status entry. Keep fixtures synthetic. A static syntax or JSON check establishes only that property. Record runtime tests, migration execution and successful startup separately. Mark DONE only when all acceptance criteria, applicable tests, documented API/schema changes, review and PR evidence are present. Keep blocked, draft and tested work distinguishable in the [status report](../PROJECT_STATUS.md).
