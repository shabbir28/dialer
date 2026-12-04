# API architecture

Use versioned JSON HTTP resources under `/api/v1`. The React client consumes the same OpenAPI document used by backend contract tests. Routes, input validation, status codes, response shapes and the specification change together. A breaking contract change requires a new API version or an agreed migration for existing clients.

## Foundation endpoints

| Method and path | Contract |
|---|---|
| `GET /api/v1/health` | Liveness. A successful request indicates the Laravel request pipeline can respond. It makes no PostgreSQL, Redis or provider request. |
| `GET /api/v1/ready` | Readiness. Check the configured isolated PostgreSQL and Redis dependencies. Return HTTP 200 when both respond and HTTP 503 with error code `service_unavailable` otherwise. The provider is outside the readiness check. |
| `GET /api/v1/openapi.json` | Return the raw OpenAPI 3.1 JSON document. This standard document is the input to Swagger-compatible tools and clients. |

The probes accept no query parameters. Reject an unexpected parameter with HTTP 422 and a JSON validation error. Readiness failure details visible to callers exclude connection strings, credentials, hostnames, SQL and stack traces. M01 routes are operational lab surfaces. Bind the development server to loopback, and plan probe access controls for any future deployment.

## JSON and request IDs

A successful API resource returns `data` and `meta.request_id`. An unsuccessful request returns `error.code`, a safe human-readable `error.message` and the same metadata. Validation errors may include field-level details. Clients branch on HTTP status and stable error code. They can display the message and give the operator the request ID.

A caller can supply a valid UUID in `X-Request-ID`. Generate a UUID when the header is absent or invalid. Return the accepted ID in the response header and use it in structured logs. OpenAPI returns its standard document format directly. Do not wrap that document in a resource envelope.

An available PostgreSQL database and Redis service produce this readiness body.

```json
{
  "data": {
    "status": "ready",
    "checks": { "postgresql": "up", "redis": "up" }
  },
  "meta": { "request_id": "521caba2-211a-4d74-b746-4cb057e70205" }
}
```

Render API exceptions consistently, including routing and validation failures when the client omits an `Accept` header. Preserve protocol-specific response headers where applicable, such as `Allow` for HTTP 405. Unhandled failures produce a safe HTTP 500 response. Protected routes use HTTP 401 for an unauthenticated caller and the resource policy's documented HTTP 403 or 404 behavior when access is denied.

## Collections and mutations

- Support integer `page` from 1 through 1,000,000 and `per_page` from 1 to 100, defaulting to 25. Include `page`, `per_page` and `total` alongside the request ID in `meta`, and return an array in `data`. Apply tenant filters before counting. Define a deterministic sort with a unique tie-breaker. Describe filters and sorting in the resource's OpenAPI operation.
- Use nouns for resources. Use GET for simple reads. Use a protected POST for decisions or downloads whose scoped inputs should stay out of URLs. Use POST for creation, PATCH for approved partial updates and DELETE for approved removals. Document success status, body, validation rules, conflicts and authorization. Define idempotency for retried imports, webhooks and other non-repeatable operations before exposing them.
- Keep external provider IDs, dates, enum values and nullability explicit. Return UTC timestamps with offsets. Mark observation age and unknown states in the owning module's schema.

## Contract verification

The local [API Reference](http://127.0.0.1:5173/api-reference) generates its searchable operation catalog, request examples, parameter details and response schemas from the served OpenAPI document.

The versioned publication is `backend/resources/openapi/v1.json`. Compose it from `foundation.json` and module fragments using `node tests/compose-openapi.mjs --write`. The default module scheme is a first-party Sanctum session. Bootstrap operations and the scoped client credential route declare their own schemes. Unsafe browser methods document the CSRF header. Use `php artisan openapi:export` from the backend to produce the same specification for client tooling. Validate the exported document with an OpenAPI validator and exercise the served document and API routes through Laravel feature tests. Include malformed query input, absent and invalid request IDs, unknown paths, incorrect methods and unavailable dependencies. Record executed checks and pending runtime dependencies in the [project status](../PROJECT_STATUS.md).
