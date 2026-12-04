import assert from "node:assert/strict";
import { randomUUID } from "node:crypto";
import test from "node:test";
import { loadLocalProbes } from "../src/local-api.ts";

function browser(t, fetch, hostname = "127.0.0.1") {
  const previous = Object.getOwnPropertyDescriptor(globalThis, "location");
  Object.defineProperty(globalThis, "location", { value: { hostname }, configurable: true });
  t.after(() => {
    if (previous) Object.defineProperty(globalThis, "location", previous);
    else delete globalThis.location;
  });
  return t.mock.method(globalThis, "fetch", fetch);
}

function reply(status, payload, id = randomUUID()) {
  return Response.json({ ...payload, meta: { request_id: id } }, {
    status, headers: { "X-Request-ID": id },
  });
}

const healthy = { data: { status: "ok" } };
const ready = { data: { status: "ready", checks: { postgresql: "up", redis: "up" } } };
const degraded = { error: { code: "service_unavailable", message: "Service Unavailable" } };

test("requests the two same-origin probes and retains independent server-generated request IDs", async (t) => {
  const ids = [randomUUID(), randomUUID()];
  const fetch = browser(t, async (path, options) => {
    assert.equal(options.mode, "same-origin");
    assert.equal(options.redirect, "error");
    assert.equal(options.credentials, "omit");
    assert.equal(options.cache, "no-store");
    return path === "/api/v1/health" ? reply(200, healthy, ids[0]) : reply(200, ready, ids[1]);
  });
  const { health, readiness } = await loadLocalProbes(new AbortController().signal);
  assert.deepEqual(fetch.mock.calls.map(({ arguments: [path] }) => path), ["/api/v1/health", "/api/v1/ready"]);
  assert.deepEqual(health.body, { ...healthy, meta: { request_id: ids[0] } });
  assert.deepEqual(readiness.body, { ...ready, meta: { request_id: ids[1] } });
});

test("shows a genuine 503 and keeps the other probe available", async (t) => {
  const id = randomUUID();
  browser(t, async (path) => path.endsWith("/ready") ? reply(503, degraded, id) : reply(200, healthy));
  const { health, readiness } = await loadLocalProbes(new AbortController().signal);
  assert.equal(health.status, 200);
  assert.equal(readiness.status, 503);
  assert.deepEqual(readiness.body, { ...degraded, meta: { request_id: id } });
});

test("keeps a valid API error separate from a failed transport", async (t) => {
  const payload = { error: { code: "internal_error", message: "Internal Server Error" } };
  browser(t, async (path) => {
    if (path.endsWith("/ready")) throw Error("test transport error");
    return reply(500, payload);
  });
  const { health, readiness } = await loadLocalProbes(new AbortController().signal);
  assert.equal(health.body.error.code, "internal_error");
  assert.match(readiness.problem, /could not be reached/);
  assert.equal(readiness.body, undefined);
});

test("rejects mismatched IDs, malformed content and extra fields without echoing the body", async (t) => {
  const cases = [
    () => new Response("<html>private-value</html>", { status: 200 }),
    () => reply(200, { data: { ...healthy.data, debug: "private-value" } }),
    () => reply(200, healthy, "private-value"),
    () => {
      const response = reply(200, healthy);
      response.headers.set("X-Request-ID", randomUUID());
      return response;
    },
  ];
  let current;
  browser(t, async () => current());
  for (const example of cases) {
    current = example;
    const { health } = await loadLocalProbes(new AbortController().signal);
    assert.match(health.problem, /M01 API contract/);
    assert.equal(health.status, 200);
    assert.doesNotMatch(JSON.stringify(health), /private-value/);
    assert.equal(health.body, undefined);
  }
});

test("restricts real reads to loopback consoles", async (t) => {
  const fetch = browser(t, () => { throw Error("unexpected network access"); }, "example.invalid");
  const snapshot = await loadLocalProbes(new AbortController().signal);
  assert.equal(fetch.mock.callCount(), 0);
  assert.match(snapshot.health.problem, /loopback/);
  assert.match(snapshot.readiness.problem, /loopback/);
});

test("propagates cancellation to both in-flight requests", async (t) => {
  const controller = new AbortController();
  const requests = [];
  browser(t, async (_path, { signal }) => {
    requests.push(signal);
    return new Promise((_resolve, reject) => signal.addEventListener("abort", () => reject(signal.reason), { once: true }));
  });
  const result = loadLocalProbes(controller.signal);
  controller.abort();
  const { health, readiness } = await result;
  assert.equal(requests.length, 2);
  assert.ok(requests.every((signal) => signal.aborted));
  assert.match(health.problem, /interrupted/);
  assert.match(readiness.problem, /interrupted/);
});
