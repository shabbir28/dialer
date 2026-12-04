# System architecture

The dialer management application stores organization-owned business data and presents authorized views of provider activity. The system of record for native dialing, signaling and media remains VICIdial and Asterisk. M01 establishes the Laravel API and its operational contracts in an isolated Windows lab. The owner authorized continued local work on M02–M20 in functional dependency order. Formal release acceptance is tracked separately.

## Architecture decisions

| Decision | Implementation consequence |
|---|---|
| Replace NestJS and backend TypeScript with PHP and Laravel. | A modular Laravel application owns HTTP routing, configuration, service bindings, validation and error handling. React and TypeScript remain the frontend stack. |
| Replace Prisma with Eloquent and Laravel migrations. | Each business module owns its application tables in PostgreSQL. Native MariaDB stays under VICIdial ownership. |
| Replace BullMQ with Laravel Queues. | Laravel workers run retryable background jobs. Use Redis for the target cache and queue backend, with environment-specific namespaces. |
| Replace Socket.IO with Laravel Reverb and Echo. | When M16 is approved, Laravel authorizes subscriptions, Reverb delivers scoped observations and the React client consumes them with Echo. |
| Replace backend Jest with PHPUnit or Pest. | Exercise the real Laravel request pipeline and verify persistence against isolated PostgreSQL. A PHP test runner owns backend coverage. |
| Keep the web client independently buildable. | Vite builds React and TypeScript with Tailwind CSS. OpenAPI defines the interface between the client and PHP service. M01 establishes contracts before feature screens. |
| Use native Windows during development. | Install runtime dependencies directly. The future deployment target is Ubuntu with Nginx and PHP-FPM. Deployment and activation require separate approval. |

## Runtime boundaries

The M01 React console runs locally through Vite. Its default in-memory fixture client renders three repeatable scenarios. An explicit local API source reads the two real probes through Vite's same-origin loopback proxy. Shared OpenAPI checks cover the response shapes. The browser has no direct PostgreSQL, Redis or provider connection.

```text
Browser (React)  ── HTTP /api/v1 ──► Laravel routes, validators and policies
                                          │
                                          ▼
                                  Module application services
                                    │        │          │
                               Eloquent   Queues    M04 read contract
                                    │        │          │
                               PostgreSQL  Redis    synthetic fixtures

Locally verified event path (M16)
  committed synthetic observation → private Reverb refresh signal → Echo → authorized HTTP snapshot
```

An HTTP controller translates validated input into an application-service call. The service owns the transaction and invokes a module-owned model, query or external interface. Bind external implementations in a Laravel service provider. A worker must be able to retry a job after a process interruption without duplicating business effects. Dispatch updates that depend on new data after its transaction commits.

Signed-in application data comes through the Laravel boundary. The independent guest preview and foundation fixtures can run offline. The browser receives normalized data with explicit scope and freshness. Redis is the required persistent cache/queue service. The local fallback uses file cache and synchronous Laravel dispatch. A cache miss can be rebuilt from the application database or a permitted observation. A WebSocket reconnect retrieves a fresh authorized snapshot before applying subsequent events.

## Review and open decisions

The original 20 modules and 63 tickets retain their business requirements and prerequisite graph. M01 owns the repository, isolated dependencies and API conventions. M02 owns identity, RBAC and audit records. M04 owns provider capability verification and the full adapter. M20 owns production observability, restore testing and release sign-off.

| Unresolved question | Where to settle it | Consequence |
|---|---|---|
| Which VICIdial revision, license terms and native reads apply? | M04-T01 capability inventory and authorized lab evidence | Use mock provider data until verified. |
| Which jurisdictions, consent evidence and retention periods apply? | M06 compliance and privacy review | Eligibility decisions default to denial when evidence or policy is unavailable. |
| Which deployment topology, event volume, latency and recovery objectives apply? | M16/M20 with the operating team | Queue sizing, freshness thresholds, high availability and recovery targets remain open. |
| Who owns each ticket, signs off on releases and has time to run the lab? | Sprint planning and M20 release review | The ticket graph specifies sequence. Dates and production activation remain unapproved. |

See [module dependencies](MODULE_DEPENDENCIES.md), [data ownership](DATABASE_ARCHITECTURE.md), [telephony boundaries](TELEPHONY_BOUNDARIES.md) and [project status](../PROJECT_STATUS.md).
