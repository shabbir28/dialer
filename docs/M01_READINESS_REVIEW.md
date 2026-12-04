# Independent M01 review · 3 December 2026

The user reviewed the architecture revision. This review compared the implementation to [AGENTS.md](../AGENTS.md), the [original M01 acceptance criteria](../mdtasks/M01-foundation.md) and the retained archive, then identified work to verify on the newly approved runtime. The [M01 completion report](PROJECT_STATUS.md) records subsequent fixes, test results and remaining acceptance gates.

## Scope and inventory

At review intake, `main` had zero commits and an empty index. A historical 46-file diff could not be reconstructed. The review included every one of the **114 non-generated Git-visible paths at intake**. Of those, 92 belonged to the canonical project and 22 were supplied local reference artifacts. Dependency trees, generated builds and private tooling were outside that count. Later additions, including the Composer lock and live API client, are assessed in the completion report.

| Area at intake | Files | What was examined |
|---|---:|---|
| Root and CI | 4 | Project instructions, README, Git exclusions and native Windows/Linux workflow, including isolated targets, generated credentials, permissions and test order |
| Laravel backend | 36 | Entrypoints, bootstrap, provider, configuration, template, module classes, migration, routes, OpenAPI, PHPUnit configuration/suites and runtime placeholders |
| React frontend | 11 | Entrypoint, components and fixtures, CSS, Vite/TypeScript settings, package manifest/lock, scenario tests and run instructions |
| Shared tests | 7 | Manifest/lock, static parser, OpenAPI validator, fixture conformance and live HTTP checker |
| Documentation and infrastructure | 13 | All eight architecture documents, revision report, status, implementation plan, environment audit and infrastructure entry point |
| Working backlog | 21 | Module boundaries, prerequisites, goal, ticket IDs, acceptance criteria and completion requirements |
| Local references | 22 | All 21 mirror documents and the original ZIP, including its 21 Markdown members |

The comparison found 20 modules, 63 unique ticket IDs, preserved prerequisites and acceptance criteria, and 21 byte-identical working/mirror pairs. ZIP SHA-256 was `7e2f5ffa2621bbebf3e746e8688458215aeb86533bba66bd887935e0c48de668`.

## Findings at intake

| Area | Finding | Required verification |
|---|---|---|
| Database destination | The guard validated the Laravel host while inherited native libpq address and service settings could affect connection selection. | Reject conflicting settings before connecting. Test with synthetic environment values and confirm actual database/role/owner/address/port before migrations. [PostgreSQL parameter rules](https://www.postgresql.org/docs/18/libpq-connect.html#LIBPQ-CONNECT-HOSTADDR) |
| Database ownership | Testing rejected the dev database, while the local environment could select the test database and keep the dev Redis namespace. | Enforce and test both environment-to-database pairings. |
| Error correlation | A provider boot failure can precede the request middleware which establishes log context. The exception reporter logged only its class, while the client received a UUID. | Drive a failed boot through the HTTP kernel, verify log/header/body correlation, and check redaction. |
| Readiness coverage | Feature tests replaced the whole readiness service. The integration workflow simulated losing Redis, leaving loss of PostgreSQL with Redis available untested. | Exercise the real service implementation for both failures. Check liveness, readiness and recovery separately. |
| Git exclusions | Existing rules covered dotenv, vendors and `.local/`. The supplied mirror, ZIPs and database artifacts elsewhere could be staged. | Added narrow exclusions and verified the controls below. The local originals were preserved. |
| Reproducibility | The original backend lacked a Composer lock, installed packages and native test evidence. The then-current React client was fixture-only. | Resolve, validate and audit the lock on the approved PHP runtime, run migrations and PHPUnit, and test the new local API mode against Laravel. |

The static review found no confirmed hardcoded credential, private key, unfinished implementation marker in executable source or production telephony connection. It included manual review of credential reads/templates/CI and signature and literal-assignment checks over the canonical text, mirror and archive members. Four CI candidates were generated runtime variables. This scan did not inspect private credentials or third-party implementation internals.

## Verification at intake

- Strict TypeScript, Vite build, all four fixture tests, all three original schema-conformance cases, three OpenAPI paths and seven examples passed. The browser check exercised the built console at desktop and mobile widths with zero API or external page requests in fixture mode. All 27 original PHP sources passed static parsing.
- The two npm lockfiles used integrity hashes on all resolved registry tarballs. The local workflow schema check passed; hosted execution requires separate evidence.
- `git check-ignore --no-index` passed for **34 ignored paths and 12 inclusion controls**. Ignored classes included environment secrets, Composer credentials, dependencies, build output, temporary database files, PostgreSQL cluster data, Redis persistence, archives and the supplied duplicate directory. Inclusion controls covered the canonical backlog, blank dotenv template, both npm locks, the Composer lock path, migration, workflow and runtime placeholders. The index was empty.
- No later-module code was found. The designed boundary retains React, Laravel and PostgreSQL, separate ownership of provider data, and mock-only telephony. The reviewed frontend has since gained a user-requested loopback API source.

## Disposition after implementation

The local profile accepts the developer-selected loopback database. The testing profile enforces the dedicated test database and login and prevents fallback to development credentials. Boot now rejects inherited libpq address/service overrides and inconsistent environments. The read-only schema verifier checks the authenticated target, migration names and existing catalog objects before the first forward migration.

The Laravel exception reporter and HTTP response now share a request ID even on bootstrap failure. Native tests exercised redaction, database and Redis failures, and request correlation. The React console gained a loopback-only API source and retained deterministic offline fixtures. Browser tests verified both sources. Composer installation, package discovery, database isolation, migration repeatability and the served OpenAPI document now have runtime evidence.

The supplied development login has cluster-superuser privileges. The authenticated test role has no superuser, database-creation or role-creation privileges. M01 used the requested private development profile and left PostgreSQL role grants intact.

The [completion report](PROJECT_STATUS.md) records the executed tests and remaining Redis and review gates. The [backend verification runbook](M01_BACKEND_VERIFICATION.md) lists the native commands and permanent lab requirements.
