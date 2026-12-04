import assert from "node:assert/strict";
import { randomUUID } from "node:crypto";
import { readContract, assertValid } from "./contract.mjs";

const origin = new URL(process.argv[2] || "http://127.0.0.1:8000");
assert.ok(["127.0.0.1", "[::1]", "localhost"].includes(origin.hostname), "Use the isolated loopback development server");
assert.ok(["http:", "https:"].includes(origin.protocol));
const expectedReadiness = process.argv[3];
assert.ok([undefined, "200", "503"].includes(expectedReadiness), "Expected readiness must be 200 or 503");

const { raw, resolved } = await readContract();
const health = "/api/v1/health";
const readiness = "/api/v1/ready";
const openapi = "/api/v1/openapi.json";
const requestId = randomUUID();

async function check(path, status, options = {}) {
  const { method = "GET", requestHeader = requestId, errorResponse } = options;
  const headers = requestHeader === null ? {} : { "X-Request-ID": requestHeader };
  const response = await fetch(new URL(path, origin), {
    method, headers, redirect: "error", signal: AbortSignal.timeout(10000),
  });
  const context = `${method} ${path} (${response.status})`;
  assert.ok(status.includes(response.status), `${context} expected ${status.join(" or ")}`);
  assert.match(response.headers.get("content-type") ?? "", /^application\/json\b/i, context);
  const pathname = new URL(path, origin).pathname;
  const contract = errorResponse ?? resolved.paths[pathname].get.responses[response.status];
  const id = response.headers.get("X-Request-ID");
  assertValid(contract.headers["X-Request-ID"].schema, id, context);
  if (requestHeader === requestId) assert.equal(id, requestId, context);
  const body = await response.json();
  assertValid(contract.content["application/json"].schema, body, context);
  if (path === openapi && response.status === 200) {
    assert.deepEqual(body, raw, "Served OpenAPI document differs from its source");
  } else {
    assert.equal(body.meta.request_id, id, context);
  }
  if (response.status === 405) {
    assert.ok(response.headers.get("allow")?.split(/,\s*/).includes("GET"), context);
  }
  console.log(context);
}

await check(health, [200]);
await check(health, [200], { requestHeader: null });
await check(health, [200], { requestHeader: "invalid" });
await check(readiness, expectedReadiness ? [Number(expectedReadiness)] : [200, 503]);
await check(`${health}?unexpected=1`, [422]);
await check(`${readiness}?unexpected=1`, [422]);
await check(openapi, [200]);
await check("/api/v1/unknown-contract-route", [404], { errorResponse: resolved.components.responses.NotFound });
await check(health, [405], { method: "POST", errorResponse: resolved.components.responses.MethodNotAllowed });
